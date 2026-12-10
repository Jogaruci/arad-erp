<?php

declare(strict_types=1);

namespace Modules\Production\Http\Controllers;

use App\Core\Http\Concerns\HandlesDatabaseWrites;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Modules\Production\Services\WoService;

/**
 * Substitutes of a BOM part, edited from the BOM:
 *  - the links are global (Inventory substitutes, the same in every BOM),
 *  - the order of preference (part + substitutes) belongs to this BOM line only.
 *
 * Direction, seen from the BOM part P and the other item S:
 *   both      - P and S can replace each other
 *   to_part   - only S can replace P (S is used in this BOM, P is not used where S is in a BOM)
 *   from_part - only P can replace S (S is NOT a substitute in this BOM)
 */
final class BomSubstituteController extends Controller
{
    use HandlesDatabaseWrites;

    public function __construct(private readonly WoService $wo) {}

    public function index(int $line): JsonResponse
    {
        return response()->json(self::listFor($this->line($line)));
    }

    /** New substitute; when the two items are already linked, nothing is added (the list shows the link to edit). */
    public function store(Request $request, int $line): JsonResponse
    {
        $l = $this->line($line);
        $d = $request->validate(['item_uuid' => ['required', 'uuid'], 'direction' => ['required', Rule::in(['both', 'to_part'])]]);
        $subId = DB::table('inv_items')->where('uuid', $d['item_uuid'])->whereNull('deleted_at')->value('id');
        abort_if($subId === null, 404);
        $partId = (int) $l->item_id;
        if ((int) $subId === $partId) {
            throw ValidationException::withMessages(['item_uuid' => 'This is the BOM part itself.']);
        }
        $link = $this->link($partId, (int) $subId);
        if ($link !== null) {
            return response()->json(self::listFor($l) + ['exists' => (int) $link->id]);
        }
        $this->guardWrite(fn () => DB::table('inv_item_substitutes')->insert([
            'item_id' => $partId, 'substitute_id' => (int) $subId, 'direction' => $d['direction'] === 'both' ? 'both' : 'forward',
            'note' => 'Added in the BOM of ' . self::productName($l), 'created_by' => $request->user()->id,
        ]));
        $this->resync($l);

        return response()->json(self::listFor($l) + ['added' => true]);
    }

    /** Change the direction of a link (global: every BOM and work order not started yet). */
    public function update(Request $request, int $line, int $link): JsonResponse
    {
        $l = $this->line($line);
        $d = $request->validate(['direction' => ['required', Rule::in(['both', 'to_part', 'from_part'])]]);
        $row = DB::table('inv_item_substitutes')->where('id', $link)->first();
        abort_if($row === null, 404);
        $partId = (int) $l->item_id;
        $other = (int) $row->item_id === $partId ? (int) $row->substitute_id : (int) $row->item_id;
        abort_if((int) $row->item_id !== $partId && (int) $row->substitute_id !== $partId, 404);
        $set = match ($d['direction']) {
            'both' => ['direction' => 'both'],
            'to_part' => ['item_id' => $partId, 'substitute_id' => $other, 'direction' => 'forward'],      // other can replace the part
            'from_part' => ['item_id' => $other, 'substitute_id' => $partId, 'direction' => 'forward'],    // the part can replace other
        };
        $this->guardWrite(fn () => DB::table('inv_item_substitutes')->where('id', $link)->update($set));
        $this->resync($l);

        return response()->json(self::listFor($l));
    }

    /** Remove the link (global). */
    public function destroy(int $line, int $link): JsonResponse
    {
        $l = $this->line($line);
        $row = DB::table('inv_item_substitutes')->where('id', $link)->first();
        abort_if($row === null || ((int) $row->item_id !== (int) $l->item_id && (int) $row->substitute_id !== (int) $l->item_id), 404);
        $this->guardWrite(fn () => DB::table('inv_item_substitutes')->where('id', $link)->delete());
        $this->resync($l);

        return response()->json(self::listFor($l));
    }

    /** Order of preference for this BOM line: item uuids, the first = preferred. */
    public function priority(Request $request, int $line): JsonResponse
    {
        $l = $this->line($line);
        $d = $request->validate(['order' => ['present', 'array', 'max:50'], 'order.*' => ['uuid']]);
        $ids = DB::table('inv_items')->whereIn('uuid', $d['order'] ?: ['00000000-0000-0000-0000-000000000000'])->pluck('id', 'uuid');
        $this->guardWrite(function () use ($l, $d, $ids): void {
            DB::table('prd_bom_line_priorities')->where('bom_line_id', $l->id)->delete();
            $rank = 1;
            foreach ($d['order'] as $uuid) {
                if (isset($ids[$uuid])) {
                    DB::table('prd_bom_line_priorities')->insertOrIgnore(['bom_line_id' => $l->id, 'item_id' => $ids[$uuid], 'rank' => $rank++]);
                }
            }
        });

        return response()->json(self::listFor($l));
    }

    /**
     * Everything linked to the BOM part of a line, in the order of preference of this line.
     *
     * @return array{part: array<string, mixed>, rows: list<array<string, mixed>>, custom: bool}
     */
    public static function listFor(object $l): array
    {
        $partId = (int) $l->item_id;
        $rank = DB::table('prd_bom_line_priorities')->where('bom_line_id', $l->id)->pluck('rank', 'item_id')->map(fn ($v) => (int) $v)->all();
        $links = DB::table('inv_item_substitutes')->where('item_id', $partId)->orWhere('substitute_id', $partId)->get();
        $ids = [$partId, ...$links->map(fn ($k) => (int) $k->item_id === $partId ? (int) $k->substitute_id : (int) $k->item_id)->all()];
        $items = DB::table('inv_items as i')->leftJoin('inv_manufacturers as m', 'm.id', '=', 'i.manufacturer_id')->whereIn('i.id', $ids)->whereNull('i.deleted_at')
            ->get(['i.id', 'i.uuid', 'i.code', 'i.name', 'i.part_number', 'i.status', 'i.is_preferred', 'i.unit_code', 'm.name as manufacturer',
                DB::raw('COALESCE((SELECT sum(quantity) FROM inv_stock_levels sl WHERE sl.item_id = i.id), 0) AS stock'),
                DB::raw('COALESCE((SELECT sum(r.quantity) FROM prd_reservations r WHERE r.item_id = i.id), 0) AS reserved')])->keyBy('id');
        $usable = [];
        $other = [];
        foreach ($ids as $id) {
            $it = $items[$id] ?? null;
            if ($it === null) {
                continue;
            }
            $link = $id === $partId ? null : $links->first(fn ($k) => (int) $k->item_id === $id || (int) $k->substitute_id === $id);
            $direction = $link === null ? null : ($link->direction === 'both' ? 'both' : ((int) $link->item_id === $partId ? 'to_part' : 'from_part'));
            $row = (object) ['id' => $id, 'uuid' => $it->uuid, 'code' => $it->code, 'name' => $it->name, 'part_number' => $it->part_number,
                'manufacturer' => $it->manufacturer, 'unit_code' => $it->unit_code, 'status' => $it->status, 'is_preferred' => (bool) $it->is_preferred,
                'stock' => (float) $it->stock, 'reserved' => (float) $it->reserved, 'free' => (float) $it->stock - (float) $it->reserved, 'is_original' => $id === $partId, 'link_id' => $link?->id, 'direction' => $direction];
            if ($direction === 'from_part') {
                $other[] = $row;
            } else {
                $usable[] = $row;
            }
        }
        $usable = WoService::ordered($usable, $rank);
        $fmt = fn ($r, bool $use) => ['uuid' => $r->uuid, 'code' => $r->code, 'name' => $r->name, 'part_number' => $r->part_number, 'manufacturer' => $r->manufacturer,
            'unit_code' => $r->unit_code, 'inactive' => $r->status === 'inactive', 'is_original' => $r->is_original, 'stock' => WoService::plain($r->stock),
            'reserved' => WoService::plain($r->reserved), 'free' => WoService::plain($r->free),
            'link_id' => $r->link_id !== null ? (int) $r->link_id : null, 'direction' => $r->direction, 'usable' => $use];

        return [
            'part' => ['code' => $items[$partId]->code ?? '', 'part_number' => $items[$partId]->part_number ?? null, 'name' => $items[$partId]->name ?? '',
                'quantity' => WoService::plain($l->quantity)],
            'rows' => [...array_map(fn ($r) => $fmt($r, true), $usable), ...array_map(fn ($r) => $fmt($r, false), $other)],
            'custom' => $rank !== [],
        ];
    }

    private function line(int $id): object
    {
        $l = DB::table('prd_bom_lines')->where('id', $id)->first();
        abort_if($l === null, 404);

        return $l;
    }

    private function link(int $a, int $b): ?object
    {
        return DB::table('inv_item_substitutes')->whereRaw('LEAST(item_id, substitute_id) = ? AND GREATEST(item_id, substitute_id) = ?', [min($a, $b), max($a, $b)])->first();
    }

    private static function productName(object $l): string
    {
        return (string) DB::table('prd_bom_revisions as r')->join('prd_boms as b', 'b.id', '=', 'r.bom_id')->join('inv_items as i', 'i.id', '=', 'b.item_id')
            ->where('r.id', $l->revision_id)->value(DB::raw("COALESCE(i.part_number, i.code)"));
    }

    /** Work orders not started yet keep their chosen parts; only a part that is no longer allowed is chosen again. */
    private function resync(object $l): void
    {
        $this->wo->syncRevision((int) $l->revision_id);
    }
}
