<?php

declare(strict_types=1);

namespace Modules\Inventory\Http\Controllers;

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

/**
 * Manual stock movements (permission inventory.stock.move):
 *   receipt  – goods in without a purchase order (samples, found stock, returned from a project),
 *   issue    – goods out without a work order / delivery note (scrap, defective found later, samples, own use),
 *   transfer – between warehouses or storage locations.
 * Every line becomes a movement with the reason as note; reference_type "manual".
 * Products with serial numbers go out with a delivery note or come back with a customer return.
 */
final class StockMoveController extends Controller
{
    use HandlesDatabaseWrites;

    public const KINDS = ['receipt' => 'Receipt (in)', 'issue' => 'Issue (out)', 'transfer' => 'Transfer'];

    public const REASONS = [
        'receipt' => ['Without purchase order', 'Sample from vendor', 'Found in stock', 'Returned from project / service', 'Other'],
        'issue' => ['Defective – scrap', 'Defective – return to vendor', 'Sample / demo', 'Own use (office, service, R&D)', 'Lost', 'Other'],
        'transfer' => ['Move to other warehouse', 'Move to other location', 'Other'],
    ];

    public function create(Request $request): Response
    {
        return Inertia::render('inventory/StockMove', [
            'kinds' => self::KINDS,
            'reasons' => self::REASONS,
            'warehouses' => DB::table('inv_warehouses')->where('is_active', true)->orderByDesc('is_default')->orderBy('sort')->orderBy('name')->get(['id', 'code', 'name', 'is_default']),
            'locations' => DB::table('inv_storage_locations')->where('is_active', true)->orderBy('code')->get(['id', 'warehouse_id', 'code', 'name']),
        ]);
    }

    /** Items with their stock in the chosen warehouse. */
    public function lookup(Request $request): JsonResponse
    {
        $warehouse = (int) $request->query('warehouse', 0);
        $words = preg_split('/\s+/u', trim((string) $request->query('q', '')), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if ($words === []) {
            return response()->json(['rows' => []]);
        }

        return response()->json(['rows' => DB::table('inv_items as i')->whereNull('i.deleted_at')
            ->whereIn('i.id', function ($sub) use ($words): void {
                $sub->select('item_id')->from('inv_item_search');
                foreach (array_slice($words, 0, 6) as $word) {
                    $sub->whereRaw('search_text LIKE erp_search_normalize(?)', ['%' . addcslashes(mb_strtolower($word), '%_\\') . '%']);
                }
            })
            ->orderBy('i.code_number')->limit(20)
            ->get(['i.uuid', 'i.code', 'i.name', 'i.part_number', 'i.unit_code', 'i.serial_tracking',
                DB::raw('COALESCE((SELECT sum(quantity) FROM inv_stock_levels sl WHERE sl.item_id = i.id AND sl.warehouse_id = ' . $warehouse . '), 0) AS stock')])
            ->map(function ($r) {
                $r->stock = rtrim(rtrim((string) $r->stock, '0'), '.') ?: '0';

                return $r;
            })]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'kind' => ['required', Rule::in(array_keys(self::KINDS))],
            'warehouse_id' => ['required', 'integer', Rule::exists('inv_warehouses', 'id')],
            'location_id' => ['nullable', 'integer'],
            'to_warehouse_id' => ['nullable', 'required_if:kind,transfer', 'integer', Rule::exists('inv_warehouses', 'id')],
            'to_location_id' => ['nullable', 'integer'],
            'reason' => ['required', 'string', 'max:100'],
            'note' => ['nullable', 'string', 'max:300'],
            'lines' => ['required', 'array', 'min:1', 'max:200'],
            'lines.*.item_uuid' => ['required', 'uuid'],
            'lines.*.quantity' => ['required', 'numeric', 'gt:0', 'max:99999999'],
        ], ['lines.required' => 'Add at least one item.']);

        $kind = $data['kind'];
        $from = (int) $data['warehouse_id'];
        $fromLoc = $this->location($data['location_id'] ?? null, $from);
        $to = $kind === 'transfer' ? (int) $data['to_warehouse_id'] : null;
        $toLoc = $kind === 'transfer' ? $this->location($data['to_location_id'] ?? null, (int) $to) : null;
        if ($kind === 'transfer' && $from === $to && $fromLoc === $toLoc) {
            throw ValidationException::withMessages(['to_warehouse_id' => 'From and to are the same.']);
        }
        $note = trim($data['reason'] . (! empty($data['note']) ? ' – ' . $data['note'] : ''));
        $items = DB::table('inv_items')->whereIn('uuid', array_column($data['lines'], 'item_uuid'))->whereNull('deleted_at')
            ->get(['id', 'uuid', 'code', 'part_number', 'serial_tracking'])->keyBy('uuid');
        $userId = (int) $request->user()->id;

        $count = $this->guardWrite(function () use ($data, $kind, $from, $fromLoc, $to, $toLoc, $note, $items, $userId): int {
            $n = 0;
            foreach ($data['lines'] as $l) {
                $item = $items[$l['item_uuid']] ?? null;
                if ($item === null) {
                    continue;
                }
                $qty = (float) $l['quantity'];
                if ($kind === 'receipt') {
                    $this->move((int) $item->id, $from, $fromLoc, $qty, 'receipt', $note, $userId);
                } else {
                    $taken = $this->takeOut($item, $from, $fromLoc, $qty, $kind === 'issue' ? 'issue' : 'transfer_out', $note, $userId);
                    if ($kind === 'transfer') {
                        $this->move((int) $item->id, (int) $to, $toLoc, $taken, 'transfer_in', $note, $userId);
                    }
                }
                $n++;
            }

            return $n;
        });

        return redirect()->route('inventory.movements.index')->with('success', self::KINDS[$kind] . ": {$count} item(s) booked.");
    }

    // ------------------------------------------------------------------

    private function location(mixed $id, int $warehouse): ?int
    {
        if (empty($id)) {
            return null;
        }
        if (! DB::table('inv_storage_locations')->where('id', $id)->where('warehouse_id', $warehouse)->exists()) {
            throw ValidationException::withMessages(['location_id' => 'The location does not belong to the warehouse.']);
        }

        return (int) $id;
    }

    private function move(int $itemId, int $warehouse, ?int $location, float $qty, string $type, string $note, int $userId): void
    {
        DB::table('inv_stock_movements')->insert([
            'item_id' => $itemId, 'warehouse_id' => $warehouse, 'location_id' => $location,
            'quantity' => sprintf('%.4F', in_array($type, ['issue', 'transfer_out'], true) ? -$qty : $qty),
            'movement_type' => $type, 'reference_type' => 'manual', 'note' => $note, 'user_id' => $userId,
        ]);
    }

    /** From the given location, or from any location of the warehouse. Returns the quantity taken. */
    private function takeOut(object $item, int $warehouse, ?int $location, float $qty, string $type, string $note, int $userId): float
    {
        $levels = DB::table('inv_stock_levels')->where('item_id', $item->id)->where('warehouse_id', $warehouse)->where('quantity', '>', 0)
            ->when($location !== null, fn ($q) => $q->where('location_id', $location))
            ->orderByRaw('location_id NULLS FIRST')->orderBy('quantity')->get(['location_id', 'quantity']);
        $left = $qty;
        foreach ($levels as $lv) {
            if ($left <= 1e-9) {
                break;
            }
            $take = min($left, (float) $lv->quantity);
            $this->move((int) $item->id, $warehouse, $lv->location_id !== null ? (int) $lv->location_id : null, $take, $type, $note, $userId);
            $left -= $take;
        }
        if ($left > 1e-9) {
            $have = $qty - $left;
            throw ValidationException::withMessages(['lines' => ($item->part_number ?: $item->code) . ': only ' . rtrim(rtrim(number_format($have, 4, '.', ''), '0'), '.') . ' in stock there.']);
        }

        return $qty;
    }
}
