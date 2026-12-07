<?php

declare(strict_types=1);

namespace Modules\Production\Http\Controllers;

use App\Core\Http\Concerns\HandlesDatabaseWrites;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Production\Services\SerialService;
use Modules\Production\Services\WoService;

/**
 * Serial numbers: product settings (on the BOM page), numbers of a work order
 * (scan / type / range, switch off for one WO) and the search page with the history of a number.
 */
final class SerialController extends Controller
{
    use HandlesDatabaseWrites;

    public const STATUSES = ['in_stock' => 'In stock', 'shipped' => 'Shipped', 'returned' => 'Returned', 'scrapped' => 'Scrapped'];

    public const SOURCES = ['scan' => 'Scanned', 'manual' => 'Typed', 'range' => 'Range', 'aster' => 'Aster Data', 'import' => 'Import'];

    public function __construct(private readonly SerialService $serials)
    {
    }

    // ---------------------------------------------------------------- product settings

    public function settings(Request $request, string $uuid): RedirectResponse
    {
        $data = $request->validate([
            'serial_tracking' => ['required', 'boolean'],
            'serial_source' => ['required', Rule::in(['scan', 'aster'])],
            'serial_prefix' => ['nullable', 'string', 'max:40', 'regex:/^[A-Za-z0-9\-_\/.]*$/'],
            'serial_digits' => ['nullable', 'integer', 'min:1', 'max:20'],
        ], ['serial_prefix.regex' => 'Letters, digits and - _ / . only.']);
        $id = DB::table('inv_items')->where('uuid', $uuid)->whereNull('deleted_at')->value('id');
        abort_if($id === null, 404);
        $this->guardWrite(fn () => DB::table('inv_items')->where('id', $id)->update([
            'serial_tracking' => $data['serial_tracking'],
            'serial_source' => $data['serial_source'],
            'serial_prefix' => ($data['serial_prefix'] ?? '') !== '' ? strtoupper(trim($data['serial_prefix'])) : null,
            'serial_digits' => $data['serial_digits'] ?? null,
            'updated_at' => now(),
        ]));

        return back()->with('success', 'Serial number settings saved.');
    }

    // ---------------------------------------------------------------- numbers of a work order (JSON)

    public function woIndex(Request $request, string $uuid): JsonResponse
    {
        $wo = $this->wo($uuid);
        $item = DB::table('inv_items')->where('id', $wo->item_id)->first(['id', 'part_number', 'serial_tracking', 'serial_source', 'serial_prefix', 'serial_digits']);
        $rows = DB::table('prd_serials as s')->leftJoin('sal_customers as c', 'c.id', '=', 's.customer_id')->where('s.wo_id', $wo->id)
            ->orderBy('s.serial')->limit(SerialService::MAX_BATCH)
            ->get(['s.uuid', 's.serial', 's.status', 's.source', 's.attributes', 's.produced_at', 'c.name as customer'])
            ->map(function ($r) {
                $r->attributes = json_decode((string) $r->attributes, true) ?: [];

                return $r;
            });

        return response()->json([
            'item' => $item,
            'quantity' => WoService::plain($wo->quantity),
            'completed' => WoService::plain($wo->completed_quantity),
            'skipped' => (bool) $wo->serials_skipped,
            'note' => $wo->serials_note,
            'required' => SerialService::requiredOnDone(),
            'next' => $item ? $this->serials->next($item) : null,
            'serials' => $rows,
            'statuses' => self::STATUSES,
            'sources' => self::SOURCES,
            'attributeLabels' => SerialService::ATTRIBUTES,
        ]);
    }

    /** Scanned / typed numbers (one per line) or a range from–to. */
    public function woAdd(Request $request, string $uuid): JsonResponse
    {
        $data = $request->validate([
            'text' => ['nullable', 'string', 'max:200000'],
            'from' => ['nullable', 'string', 'max:60'],
            'to' => ['nullable', 'string', 'max:60'],
            'source' => ['nullable', Rule::in(['scan', 'manual'])],
        ]);
        $wo = $this->wo($uuid);
        if ($wo->status === 'cancelled') {
            throw ValidationException::withMessages(['serials' => 'The work order is cancelled.']);
        }
        $item = DB::table('inv_items')->where('id', $wo->item_id)->first(['id', 'serial_prefix', 'serial_digits']);
        if (! empty($data['from']) || ! empty($data['to'])) {
            $list = $this->serials->range($item, (string) ($data['from'] ?? ''), (string) ($data['to'] ?? $data['from'] ?? ''));
            $source = 'range';
        } else {
            $list = preg_split('/[\r\n,;\t]+/', (string) ($data['text'] ?? ''), -1, PREG_SPLIT_NO_EMPTY) ?: [];
            if (count($list) > SerialService::MAX_BATCH) {
                throw ValidationException::withMessages(['serials' => 'At most ' . SerialService::MAX_BATCH . ' numbers at once.']);
            }
            $source = $data['source'] ?? 'scan';
        }
        $result = $this->guardWrite(fn () => $this->serials->addToWo($wo, array_map(fn ($s) => ['serial' => $s], $list), $source, (int) $request->user()->id));

        return response()->json($result);
    }

    public function woRemove(Request $request, string $uuid, string $serial): JsonResponse
    {
        $wo = $this->wo($uuid);
        $s = DB::table('prd_serials')->where('uuid', $serial)->where('wo_id', $wo->id)->first(['id', 'status', 'serial']);
        abort_if($s === null, 404);
        if ($s->status !== 'in_stock' || DB::table('sal_delivery_serials')->where('serial_id', $s->id)->exists()) {
            throw ValidationException::withMessages(['serials' => "{$s->serial} is on a delivery note – it cannot be removed."]);
        }
        $this->guardWrite(fn () => DB::table('prd_serials')->where('id', $s->id)->delete());

        return response()->json(['ok' => true]);
    }

    /** No serial numbers of ours for this WO (e.g. the customer's own numbers). */
    public function woSkip(Request $request, string $uuid): JsonResponse
    {
        $data = $request->validate(['skipped' => ['required', 'boolean'], 'note' => ['nullable', 'string', 'max:300']]);
        $wo = $this->wo($uuid);
        $this->guardWrite(function () use ($wo, $data, $request): void {
            DB::table('prd_work_orders')->where('id', $wo->id)->update([
                'serials_skipped' => $data['skipped'], 'serials_note' => $data['note'] ?? null, 'updated_at' => now(),
            ]);
            DB::table('prd_wo_events')->insert(['wo_id' => $wo->id, 'event' => 'edited', 'user_id' => $request->user()->id,
                'note' => $data['skipped'] ? 'Serial numbers switched off for this WO' . (! empty($data['note']) ? ': ' . $data['note'] : '') : 'Serial numbers switched on again']);
        });

        return response()->json(['ok' => true]);
    }

    // ---------------------------------------------------------------- search

    public function index(Request $request): Response
    {
        $f = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in(array_keys(self::STATUSES))],
        ]);
        $query = DB::table('prd_serials as s')->join('inv_items as i', 'i.id', '=', 's.item_id')
            ->leftJoin('prd_work_orders as w', 'w.id', '=', 's.wo_id')
            ->leftJoin('sal_customers as c', 'c.id', '=', 's.customer_id')
            ->leftJoin('sal_deliveries as d', 'd.id', '=', 's.delivery_id');
        $q = trim((string) ($f['q'] ?? ''));
        if ($q !== '') {
            // a MAC typed without separators: aabbccddeeff -> AA:BB:CC:DD:EE:FF
            $hex = strtoupper((string) preg_replace('/[^0-9A-Fa-f]/', '', $q));
            $term = strlen($hex) === 12 && preg_match('/^[0-9A-F:\-. ]+$/i', $q) && ! ctype_digit($hex) ? implode(':', str_split($hex, 2)) : $q;
            $like = '%' . addcslashes(mb_strtoupper($term), '%_\\') . '%';
            $query->where(fn ($w) => $w->whereRaw('upper(s.serial) LIKE ?', [$like])->orWhereRaw('upper(COALESCE(i.part_number, \'\')) LIKE ?', [$like])
                ->orWhereRaw('upper(w.number) LIKE ?', [$like])->orWhereRaw('upper(COALESCE(c.name, \'\')) LIKE ?', [$like])
                ->orWhereRaw('upper(s.attributes::text) LIKE ?', [$like]));
        }
        if (! empty($f['status'])) {
            $query->where('s.status', $f['status']);
        }

        return Inertia::render('production/Serials', [
            'filters' => ['q' => $q, 'status' => $f['status'] ?? ''],
            'statuses' => self::STATUSES,
            'sources' => self::SOURCES,
            'attributeLabels' => SerialService::ATTRIBUTES,
            'total' => (clone $query)->count(),
            'rows' => $query->orderByDesc('s.id')->limit(300)->get([
                's.uuid', 's.serial', 's.status', 's.source', 's.attributes', 's.produced_at', 's.shipped_at', 'i.uuid as item_uuid', 'i.part_number', 'i.name',
                'w.uuid as wo_uuid', 'w.number as wo_number', 'c.name as customer', 'd.uuid as delivery_uuid', 'd.number as delivery_number',
            ])->map(function ($r) {
                $r->attributes = json_decode((string) $r->attributes, true) ?: [];

                return $r;
            }),
        ]);
    }

    private function wo(string $uuid): object
    {
        $wo = DB::table('prd_work_orders')->where('uuid', $uuid)->first();
        abort_if($wo === null, 404);

        return $wo;
    }
}
