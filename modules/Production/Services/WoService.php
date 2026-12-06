<?php

declare(strict_types=1);

namespace Modules\Production\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Work order lines: a copy of the BOM revision with the part actually used
 * (BOM part or a substitute). Until production starts the lines follow the BOM;
 * chosen substitutes and skipped optional parts are kept.
 */
final class WoService
{
    /**
     * Parts that can be used for each BOM part: the part itself and its substitutes,
     * best first (preferred, then most in stock).
     *
     * @param list<int> $bomItemIds
     * @return array<int, list<object>> bom item id => candidates {id, uuid, code, name, part_number, is_preferred, stock, is_original}
     */
    public function candidates(array $bomItemIds): array
    {
        if ($bomItemIds === []) {
            return [];
        }
        $ids = implode(',', array_map('intval', array_unique($bomItemIds)));
        $rows = DB::select("
            SELECT c.bom_item_id, i.id, i.uuid, i.code, i.name, i.part_number, i.status, i.is_preferred, i.unit_code,
                   COALESCE((SELECT sum(quantity) FROM inv_stock_levels sl WHERE sl.item_id = i.id), 0) AS stock,
                   (i.id = c.bom_item_id) AS is_original
              FROM (SELECT id AS bom_item_id, id AS candidate_id FROM inv_items WHERE id IN ({$ids})
                    UNION
                    SELECT item_id, substitute_id FROM inv_item_substitutes_resolved WHERE item_id IN ({$ids})) c
              JOIN inv_items i ON i.id = c.candidate_id AND i.deleted_at IS NULL
             ORDER BY c.bom_item_id, i.is_preferred DESC, stock DESC, (i.id = c.bom_item_id) DESC, i.code_number");

        $result = [];
        foreach ($rows as $r) {
            $result[(int) $r->bom_item_id][] = $r;
        }

        return $result;
    }

    public function defaultChoice(int $bomItemId, array $candidates): int
    {
        return (int) ($candidates[$bomItemId][0]->id ?? $bomItemId);
    }

    /** Fill / update the lines of a work order from its BOM revision (only before production starts). */
    public function sync(int $woId): void
    {
        $wo = DB::table('prd_work_orders')->where('id', $woId)->first(['id', 'bom_revision_id', 'started_quantity', 'status']);
        if ($wo === null || (float) $wo->started_quantity > 0 || ! in_array($wo->status, ['draft', 'parts_ordered'], true)) {
            return;
        }

        $bomLines = DB::table('prd_bom_lines')->where('revision_id', $wo->bom_revision_id)->orderBy('sort')->orderBy('id')->get();
        $existing = DB::table('prd_wo_lines')->where('wo_id', $woId)->get()->keyBy('bom_line_id');
        $candidates = $this->candidates($bomLines->pluck('item_id')->map(fn ($v) => (int) $v)->all());

        $keep = [];
        foreach ($bomLines as $bl) {
            $line = $existing[$bl->id] ?? null;
            $data = [
                'bom_item_id' => $bl->item_id,
                'designators' => $bl->designators,
                'quantity_per' => $bl->quantity,
                'is_optional' => $bl->is_optional,
                'sort' => $bl->sort,
                'updated_at' => now(),
            ];
            if ($line === null) {
                $keep[] = DB::table('prd_wo_lines')->insertGetId($data + [
                    'wo_id' => $woId, 'bom_line_id' => $bl->id, 'item_id' => $this->defaultChoice((int) $bl->item_id, $candidates),
                ]);
                continue;
            }
            $keep[] = $line->id;
            if ((int) $line->bom_item_id !== (int) $bl->item_id) {
                $data['item_id'] = $this->defaultChoice((int) $bl->item_id, $candidates); // other part in the BOM: choose again
            }
            if (! $bl->is_optional) {
                $data['is_skipped'] = false;
            }
            DB::table('prd_wo_lines')->where('id', $line->id)->update($data);
        }
        DB::table('prd_wo_lines')->where('wo_id', $woId)->whereNotIn('id', $keep ?: [0])->delete();
    }

    /** After a BOM revision was edited: every work order not started yet follows it. */
    public function syncRevision(int $revisionId): void
    {
        DB::table('prd_work_orders')->where('bom_revision_id', $revisionId)->whereIn('status', ['draft', 'parts_ordered'])
            ->where('started_quantity', 0)->pluck('id')
            ->each(fn ($id) => $this->sync((int) $id));
    }

    /**
     * New work order for a product with the current BOM revision (lines filled from the BOM).
     * Throws a validation error when the product has no BOM with parts.
     */
    public function create(int $itemId, string $quantity, ?string $dueDate, int $priority, ?string $instructions, int $userId,
        string $source = 'manual', ?string $sourceRef = null): int
    {
        $name = (string) DB::table('inv_items')->where('id', $itemId)->value('name');
        $revisionId = DB::table('prd_bom_revisions as r')->join('prd_boms as b', 'b.id', '=', 'r.bom_id')
            ->where('b.item_id', $itemId)->where('r.is_current', true)->value('r.id');
        if ($revisionId === null || ! DB::table('prd_bom_lines')->where('revision_id', $revisionId)->exists()) {
            throw \Illuminate\Validation\ValidationException::withMessages(['general' => "{$name} has no BOM with parts yet."]);
        }
        $warehouseId = DB::table('inv_warehouses')->where('is_default', true)->value('id') ?? DB::table('inv_warehouses')->orderBy('sort')->value('id');

        $id = (int) DB::table('prd_work_orders')->insertGetId([
            'item_id' => $itemId, 'bom_revision_id' => $revisionId, 'quantity' => $quantity, 'due_date' => $dueDate,
            'priority' => $priority, 'instructions' => $instructions, 'warehouse_id' => $warehouseId, 'created_by' => $userId,
            'source' => $source, 'source_ref' => $sourceRef,
        ]);
        $this->sync($id);
        $this->event($id, 'created', $userId, $sourceRef ? "From {$sourceRef}" : null, $quantity);

        return $id;
    }

    public function event(int $woId, string $event, ?int $userId, ?string $note = null, ?string $quantity = null, ?int $stageId = null): void
    {
        DB::table('prd_wo_events')->insert([
            'wo_id' => $woId, 'event' => $event, 'user_id' => $userId, 'note' => $note, 'quantity' => $quantity, 'stage_id' => $stageId,
        ]);
    }

    /** lines with item details, candidates and stock for the WO screen */
    public function lines(object $wo, bool $withPrice): Collection
    {
        $lines = DB::table('prd_wo_lines as l')
            ->join('inv_items as bi', 'bi.id', '=', 'l.bom_item_id')
            ->join('inv_items as i', 'i.id', '=', 'l.item_id')
            ->leftJoin('inv_manufacturers as m', 'm.id', '=', 'i.manufacturer_id')
            ->leftJoin('inv_categories as c', 'c.id', '=', 'i.category_id')
            ->leftJoin('files as fl', 'fl.id', '=', 'i.image_file_id')
            ->where('l.wo_id', $wo->id)
            ->orderBy('l.sort')->orderBy('l.id')
            ->get([
                'l.id', 'l.designators', 'l.quantity_per', 'l.is_optional', 'l.is_skipped', 'l.consumed_quantity', 'l.item_id', 'l.bom_item_id',
                'bi.code as bom_code', 'bi.part_number as bom_part_number', 'bi.name as bom_name',
                'i.uuid', 'i.code', 'i.part_number', 'i.name', 'i.unit_code', 'm.name as manufacturer', 'c.name as category',
                'i.cost_price', 'i.cost_currency',
                DB::raw('COALESCE(fl.uuid, inv_default_image_uuid(i.package_id, i.category_id)) AS image_uuid'),
                DB::raw('COALESCE((SELECT sum(quantity) FROM inv_stock_levels sl WHERE sl.item_id = i.id), 0) AS stock'),
            ]);
        $candidates = $this->candidates($lines->pluck('bom_item_id')->map(fn ($v) => (int) $v)->all());
        $remaining = (float) $wo->quantity - (float) $wo->started_quantity;

        return $lines->map(function ($l) use ($candidates, $remaining, $withPrice) {
            $l->thumb = $l->image_uuid ? route('inventory.files.show', [$l->image_uuid, 'thumb']) : null;
            $l->required = self::plain((float) $l->quantity_per * $remaining);
            $l->short = ! $l->is_skipped && (float) $l->stock < (float) $l->quantity_per * $remaining;
            $l->quantity_per = self::plain($l->quantity_per);
            $l->stock = self::plain($l->stock);
            $l->consumed_quantity = self::plain($l->consumed_quantity);
            $l->cost_price = $withPrice ? self::plain($l->cost_price) : null;
            $l->cost_currency = $withPrice ? $l->cost_currency : null;
            $l->candidates = array_map(fn ($c) => [
                'id' => (int) $c->id, 'code' => $c->code, 'name' => $c->name, 'part_number' => $c->part_number,
                'is_preferred' => (bool) $c->is_preferred, 'is_original' => (bool) $c->is_original, 'stock' => self::plain($c->stock),
                'inactive' => $c->status === 'inactive',
            ], $candidates[(int) $l->bom_item_id] ?? []);
            unset($l->image_uuid);

            return $l;
        });
    }

    public static function plain(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        $s = is_float($value) ? rtrim(rtrim(number_format($value, 4, '.', ''), '0'), '.') : (string) $value;

        return str_contains($s, '.') ? rtrim(rtrim($s, '0'), '.') : $s;
    }
}
