<?php

declare(strict_types=1);

namespace Modules\Inventory\Http\Controllers;

use App\Core\Http\Concerns\HandlesDatabaseWrites;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * "Verify quantity": an employee enters the counted quantity, the system stores
 * the count (who, when, system quantity, counted quantity) and corrects the stock
 * with an adjustment movement. History shows all movements and counts of an item.
 */
final class StockCountController extends Controller
{
    use HandlesDatabaseWrites;

    public function store(Request $request, string $uuid): JsonResponse
    {
        $item = $this->item($uuid);
        $data = $request->validate([
            'warehouse_id' => ['required', 'integer', Rule::exists('inv_warehouses', 'id')->where('is_active', true)],
            'counted_qty' => ['required', 'numeric', 'min:0', 'max:999999999'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        $result = $this->guardWrite(function () use ($request, $item, $data): array {
            // lock the item row so two people counting at once do not mix up. (Not the stock rows: the app may only
            // read inv_stock_levels – the movement trigger keeps it – and FOR UPDATE needs the UPDATE right.)
            DB::table('inv_items')->where('id', $item->id)->lockForUpdate()->first(['id']);
            $levels = DB::table('inv_stock_levels')->where('item_id', $item->id)->where('warehouse_id', $data['warehouse_id'])
                ->get(['id', 'location_id', 'quantity']);
            $system = (float) $levels->sum('quantity');
            $counted = (float) $data['counted_qty'];
            $diff = round($counted - $system, 4);
            $userId = (int) $request->user()->id;

            $movementId = null;
            if (abs($diff) >= 0.00005) {
                $movementId = DB::table('inv_stock_movements')->insertGetId([
                    'item_id' => $item->id,
                    'warehouse_id' => $data['warehouse_id'],
                    'quantity' => $diff,
                    'movement_type' => 'adjustment',
                    'reference_type' => 'stock_count',
                    'note' => trim('Stock count: ' . $this->n($system) . ' → ' . $this->n($counted) . '. ' . ($data['note'] ?? '')),
                    'user_id' => $userId,
                ]);
            }

            DB::table('inv_stock_counts')->insert([
                'item_id' => $item->id,
                'warehouse_id' => $data['warehouse_id'],
                'system_qty' => $system,
                'counted_qty' => $counted,
                'movement_id' => $movementId,
                'note' => $data['note'] ?? null,
                'user_id' => $userId,
            ]);

            return ['system' => $system, 'counted' => $counted, 'difference' => $diff];
        });

        return response()->json($result);
    }

    public function history(string $uuid): JsonResponse
    {
        $item = $this->item($uuid);

        $movements = DB::table('inv_stock_movements as m')
            ->join('inv_warehouses as w', 'w.id', '=', 'm.warehouse_id')
            ->leftJoin('users as u', 'u.id', '=', 'm.user_id')
            ->where('m.item_id', $item->id)
            ->orderByDesc('m.occurred_at')->orderByDesc('m.id')->limit(200)
            ->get(['m.id', 'm.occurred_at', 'm.movement_type', 'm.quantity', 'm.reference_type', 'm.note', 'w.name as warehouse', 'u.name as user']);

        $counts = DB::table('inv_stock_counts as c')
            ->join('inv_warehouses as w', 'w.id', '=', 'c.warehouse_id')
            ->leftJoin('users as u', 'u.id', '=', 'c.user_id')
            ->where('c.item_id', $item->id)
            ->orderByDesc('c.counted_at')->limit(100)
            ->get(['c.counted_at', 'c.system_qty', 'c.counted_qty', 'c.difference', 'c.note', 'w.name as warehouse', 'u.name as user']);

        $fmt = fn ($rows, array $fields) => $rows->map(function ($r) use ($fields) {
            foreach ($fields as $f) {
                $r->{$f} = $this->n($r->{$f});
            }

            return $r;
        });

        return response()->json([
            'movements' => $fmt($movements, ['quantity']),
            'counts' => $fmt($counts, ['system_qty', 'counted_qty', 'difference']),
        ]);
    }

    private function item(string $uuid): object
    {
        $item = DB::table('inv_items')->where('uuid', $uuid)->whereNull('deleted_at')->first(['id', 'code', 'unit_code']);
        abort_if($item === null, 404);

        return $item;
    }

    private function n(mixed $v): string
    {
        $s = (string) $v;

        return str_contains($s, '.') ? (rtrim(rtrim($s, '0'), '.') ?: '0') : $s;
    }
}
