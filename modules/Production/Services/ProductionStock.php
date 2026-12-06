<?php

declare(strict_types=1);

namespace Modules\Production\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Stock movements of work orders:
 *   start      -> parts out   (production_out), per started quantity
 *   done       -> product in  (production_in)
 *   rest back  -> parts in    (return), for units not made when the WO is closed or cancelled
 * Must run inside a transaction.
 */
final class ProductionStock
{
    public function __construct(private readonly WoService $wo)
    {
    }

    /** How many units can be started with the stock of the warehouse; and what is missing for $quantity. */
    public function check(object $wo, float $quantity): array
    {
        $lines = DB::table('prd_wo_lines as l')->join('inv_items as i', 'i.id', '=', 'l.item_id')
            ->where('l.wo_id', $wo->id)->where('l.is_skipped', false)
            ->get(['l.id', 'l.item_id', 'l.quantity_per', 'i.code', 'i.name', 'i.part_number', 'i.unit_code',
                DB::raw('COALESCE((SELECT sum(quantity) FROM inv_stock_levels sl WHERE sl.item_id = l.item_id AND sl.warehouse_id = ' . (int) $wo->warehouse_id . '), 0) AS stock')]);

        // the same part can be on several lines: add the needs up
        $need = [];
        $stock = [];
        foreach ($lines as $l) {
            $need[$l->item_id] = ($need[$l->item_id] ?? 0) + (float) $l->quantity_per;
            $stock[$l->item_id] = (float) $l->stock;
        }
        $max = (float) $wo->quantity - (float) $wo->started_quantity;
        $missing = [];
        foreach ($need as $itemId => $per) {
            $max = min($max, floor($stock[$itemId] / $per + 1e-9));
            if ($stock[$itemId] + 1e-9 < $per * $quantity) {
                $l = $lines->firstWhere('item_id', $itemId);
                $missing[] = [
                    'code' => $l->code, 'name' => $l->name, 'part_number' => $l->part_number, 'unit' => $l->unit_code,
                    'needed' => WoService::plain($per * $quantity), 'stock' => WoService::plain($stock[$itemId]),
                    'missing' => WoService::plain($per * $quantity - $stock[$itemId]),
                ];
            }
        }

        return ['max' => max(0, $max), 'missing' => $missing];
    }

    public function start(object $wo, float $quantity, int $userId): void
    {
        $check = $this->check($wo, $quantity);
        if ($check['missing'] !== []) {
            $list = implode('; ', array_map(fn ($m) => ($m['part_number'] ?: $m['code']) . " missing {$m['missing']} {$m['unit']}", $check['missing']));
            throw ValidationException::withMessages(['general' => "Not enough parts for {$quantity}: {$list}. "
                . ($check['max'] > 0 ? "You can start {$check['max']} now (Start partial)." : 'Buy the parts or leave out optional ones.')]);
        }

        $lines = DB::table('prd_wo_lines')->where('wo_id', $wo->id)->where('is_skipped', false)->get(['id', 'item_id', 'quantity_per']);
        foreach ($lines as $l) {
            $qty = (float) $l->quantity_per * $quantity;
            $this->takeOut((int) $l->item_id, (int) $wo->warehouse_id, $qty, $wo, $userId);
            DB::table('prd_wo_lines')->where('id', $l->id)->update(['consumed_quantity' => DB::raw('consumed_quantity + ' . sprintf('%.4F', $qty)), 'updated_at' => now()]);
        }
        DB::table('prd_work_orders')->where('id', $wo->id)->update([
            'started_quantity' => DB::raw('started_quantity + ' . sprintf('%.4F', $quantity)),
            'status' => 'in_production',
            'started_at' => $wo->started_at ?? now(),
            'updated_at' => now(),
        ]);
        $this->wo->event((int) $wo->id, 'started', $userId, null, (string) $quantity);
    }

    /** Products into stock. $final closes the WO; the rest (started, not made) is scrap or goes back as parts. */
    public function complete(object $wo, float $quantity, bool $final, string $rest, int $userId, ?string $note): void
    {
        $open = (float) $wo->started_quantity - (float) $wo->completed_quantity;
        if ($quantity < 0 || $quantity > $open + 1e-9) {
            throw ValidationException::withMessages(['quantity' => 'At most ' . WoService::plain($open) . ' (started and not finished yet).']);
        }
        if ($quantity > 0) {
            DB::table('inv_stock_movements')->insert([
                'item_id' => $wo->item_id, 'warehouse_id' => $wo->warehouse_id, 'quantity' => $quantity, 'movement_type' => 'production_in',
                'reference_type' => 'work_order', 'reference_id' => $wo->id, 'note' => $wo->number, 'user_id' => $userId,
            ]);
        }
        $data = ['completed_quantity' => DB::raw('completed_quantity + ' . sprintf('%.4F', $quantity)), 'updated_at' => now()];

        if (! $final) {
            DB::table('prd_work_orders')->where('id', $wo->id)->update($data);
            $this->wo->event((int) $wo->id, 'completed_partial', $userId, $note, (string) $quantity);

            return;
        }

        $notMade = $open - $quantity;
        $restNote = '';
        if ($notMade > 1e-9) {
            if ($rest === 'return') {
                $this->giveBack($wo, $notMade, $userId);
                $restNote = 'parts for ' . WoService::plain($notMade) . ' units returned to stock';
            } else {
                $restNote = 'parts for ' . WoService::plain($notMade) . ' units written off (scrap)';
            }
        }
        DB::table('prd_work_orders')->where('id', $wo->id)->update($data + ['status' => 'done', 'closed_at' => now()]);
        $this->wo->event((int) $wo->id, 'completed', $userId, trim(implode(' · ', array_filter([$note, $restNote]))) ?: null, (string) $quantity);
    }

    /** Cancel a started WO: parts of the units not finished go back to stock. */
    public function cancelStarted(object $wo, int $userId, ?string $note): void
    {
        $notMade = (float) $wo->started_quantity - (float) $wo->completed_quantity;
        if ($notMade > 1e-9) {
            $this->giveBack($wo, $notMade, $userId);
        }
        DB::table('prd_work_orders')->where('id', $wo->id)->update(['status' => 'cancelled', 'closed_at' => now(), 'updated_at' => now()]);
        $this->wo->event((int) $wo->id, 'cancelled', $userId, trim(($note ? $note . ' · ' : '') . 'parts for ' . WoService::plain($notMade) . ' units returned'));
    }

    private function giveBack(object $wo, float $units, int $userId): void
    {
        $lines = DB::table('prd_wo_lines')->where('wo_id', $wo->id)->where('is_skipped', false)
            ->get(['id', 'item_id', 'quantity_per', 'consumed_quantity', 'returned_quantity']);
        foreach ($lines as $l) {
            $qty = min((float) $l->quantity_per * $units, (float) $l->consumed_quantity - (float) $l->returned_quantity);
            if ($qty <= 1e-9) {
                continue;
            }
            DB::table('inv_stock_movements')->insert([
                'item_id' => $l->item_id, 'warehouse_id' => $wo->warehouse_id, 'quantity' => $qty, 'movement_type' => 'return',
                'reference_type' => 'work_order', 'reference_id' => $wo->id, 'note' => "Return from {$wo->number}", 'user_id' => $userId,
            ]);
            DB::table('prd_wo_lines')->where('id', $l->id)->update(['returned_quantity' => DB::raw('returned_quantity + ' . sprintf('%.4F', $qty)), 'updated_at' => now()]);
        }
    }

    /** Take parts from the warehouse, from any storage location (the stock may be split over bins). */
    private function takeOut(int $itemId, int $warehouseId, float $quantity, object $wo, int $userId): void
    {
        $left = $quantity;
        $levels = DB::select('SELECT location_id, quantity FROM inv_stock_levels WHERE item_id = ? AND warehouse_id = ? AND quantity > 0
                              ORDER BY location_id NULLS FIRST, quantity', [$itemId, $warehouseId]);
        foreach ($levels as $lv) {
            if ($left <= 1e-9) {
                break;
            }
            $take = min($left, (float) $lv->quantity);
            DB::table('inv_stock_movements')->insert([
                'item_id' => $itemId, 'warehouse_id' => $warehouseId, 'location_id' => $lv->location_id, 'quantity' => -$take,
                'movement_type' => 'production_out', 'reference_type' => 'work_order', 'reference_id' => $wo->id, 'note' => $wo->number, 'user_id' => $userId,
            ]);
            $left -= $take;
        }
        if ($left > 1e-9) {
            throw ValidationException::withMessages(['general' => 'Stock changed in the meantime – check the parts and try again.']);
        }
    }
}
