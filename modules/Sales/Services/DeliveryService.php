<?php

declare(strict_types=1);

namespace Modules\Sales\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Production\Services\SerialService;

/**
 * Delivery notes: goods leave the warehouse to a customer.
 * Serial-tracked products: the serial numbers of the shipped pieces (scanned, typed, a whole WO batch, a range).
 * On "Shipped": stock out ("issue" movements), serial numbers -> shipped to the customer.
 */
final class DeliveryService
{
    public function __construct(private readonly SerialService $serials)
    {
    }

    /** Already shipped or on open delivery notes per sales order. */
    public function deliveredForOrder(int $orderId, ?int $exceptDeliveryId = null): float
    {
        $q = DB::table('sal_delivery_lines as l')->join('sal_deliveries as d', 'd.id', '=', 'l.delivery_id')
            ->where('l.order_id', $orderId)->where('d.status', '<>', 'cancelled');
        if ($exceptDeliveryId) {
            $q->where('d.id', '<>', $exceptDeliveryId);
        }

        return (float) $q->sum('l.quantity');
    }

    /**
     * Attaches serial numbers to a line.
     *
     * @param list<string> $list
     * @return array{added: int, errors: list<array{serial: string, error: string}>}
     */
    public function addSerials(object $delivery, object $line, array $list): array
    {
        $item = DB::table('inv_items')->where('id', $line->item_id)->first(['id', 'part_number', 'code']);
        $count = (int) DB::table('sal_delivery_serials')->where('line_id', $line->id)->count();
        $added = 0;
        $errors = [];
        foreach ($list as $raw) {
            $serial = $this->serials->normalize((string) $raw);
            if ($serial === '') {
                continue;
            }
            $s = DB::table('prd_serials')->whereRaw('upper(serial) = ?', [$serial])->first(['id', 'item_id', 'status']);
            if ($s === null) {
                $errors[] = ['serial' => $serial, 'error' => 'not in the system'];

                continue;
            }
            if ((int) $s->item_id !== (int) $item->id) {
                $other = DB::table('inv_items')->where('id', $s->item_id)->value('part_number');
                $errors[] = ['serial' => $serial, 'error' => "belongs to {$other}"];

                continue;
            }
            if ($s->status !== 'in_stock' && $s->status !== 'returned') {
                $errors[] = ['serial' => $serial, 'error' => 'already shipped'];

                continue;
            }
            $on = DB::table('sal_delivery_serials as ds')->join('sal_delivery_lines as l', 'l.id', '=', 'ds.line_id')
                ->join('sal_deliveries as d', 'd.id', '=', 'l.delivery_id')
                ->where('ds.serial_id', $s->id)->where('d.status', 'draft')->first(['d.id', 'd.number']);
            if ($on) {
                if ((int) $on->id !== (int) $delivery->id) {
                    $errors[] = ['serial' => $serial, 'error' => "already on {$on->number}"];
                }

                continue;   // already on this delivery note
            }
            if ($count >= (float) $line->quantity) {
                $errors[] = ['serial' => $serial, 'error' => 'more numbers than the quantity of the line'];

                continue;
            }
            DB::table('sal_delivery_serials')->insert(['line_id' => $line->id, 'serial_id' => $s->id]);
            $count++;
            $added++;
        }

        return ['added' => $added, 'errors' => $errors];
    }

    /** Serial numbers of a WO that are in stock and not on another delivery note. @return list<string> */
    public function freeSerialsOfWo(int $woId, int $itemId): array
    {
        return DB::table('prd_serials as s')->where('s.wo_id', $woId)->where('s.item_id', $itemId)->whereIn('s.status', ['in_stock', 'returned'])
            ->whereNotExists(fn ($q) => $q->from('sal_delivery_serials as ds')->join('sal_delivery_lines as l', 'l.id', '=', 'ds.line_id')
                ->join('sal_deliveries as d', 'd.id', '=', 'l.delivery_id')->whereColumn('ds.serial_id', 's.id')->where('d.status', 'draft'))
            ->orderBy('s.serial')->pluck('s.serial')->all();
    }

    public function ship(object $delivery, int $userId): void
    {
        $lines = DB::table('sal_delivery_lines as l')->join('inv_items as i', 'i.id', '=', 'l.item_id')->where('l.delivery_id', $delivery->id)
            ->orderBy('l.sort')->get(['l.id', 'l.item_id', 'l.quantity', 'i.part_number', 'i.code', 'i.serial_tracking']);
        if ($lines->isEmpty()) {
            throw ValidationException::withMessages(['general' => 'The delivery note has no lines.']);
        }
        $required = SerialService::requiredOnDone();
        foreach ($lines as $l) {
            $n = (int) DB::table('sal_delivery_serials')->where('line_id', $l->id)->count();
            $label = $l->part_number ?: $l->code;
            if ($n > 0 && abs($n - (float) $l->quantity) > 1e-9) {
                throw ValidationException::withMessages(['general' => "{$label}: {$n} serial numbers for quantity " . rtrim(rtrim((string) $l->quantity, '0'), '.') . '. They must match.']);
            }
            if ($required && $l->serial_tracking && $n === 0) {
                throw ValidationException::withMessages(['general' => "{$label}: scan the serial numbers of the shipped pieces."]);
            }
        }

        foreach ($lines as $l) {
            $left = (float) $l->quantity;
            $levels = DB::select('SELECT location_id, quantity FROM inv_stock_levels WHERE item_id = ? AND warehouse_id = ? AND quantity > 0
                                  ORDER BY location_id NULLS FIRST, quantity', [$l->item_id, $delivery->warehouse_id]);
            foreach ($levels as $lv) {
                if ($left <= 1e-9) {
                    break;
                }
                $take = min($left, (float) $lv->quantity);
                DB::table('inv_stock_movements')->insert([
                    'item_id' => $l->item_id, 'warehouse_id' => $delivery->warehouse_id, 'location_id' => $lv->location_id, 'quantity' => -$take,
                    'movement_type' => 'issue', 'reference_type' => 'delivery_note', 'reference_id' => $delivery->id, 'note' => $delivery->number, 'user_id' => $userId,
                ]);
                $left -= $take;
            }
            if ($left > 1e-9) {
                $label = $l->part_number ?: $l->code;
                throw ValidationException::withMessages(['general' => "{$label}: not enough in stock (" . rtrim(rtrim(number_format($left, 4, '.', ''), '0'), '.') . ' missing).']);
            }
        }

        DB::table('prd_serials')->whereIn('id', function ($q) use ($delivery): void {
            $q->select('ds.serial_id')->from('sal_delivery_serials as ds')->join('sal_delivery_lines as l', 'l.id', '=', 'ds.line_id')->where('l.delivery_id', $delivery->id);
        })->update(['status' => 'shipped', 'customer_id' => $delivery->customer_id, 'delivery_id' => $delivery->id, 'shipped_at' => now(), 'updated_at' => now()]);

        DB::table('sal_deliveries')->where('id', $delivery->id)->update(['status' => 'shipped', 'shipped_by' => $userId, 'shipped_at' => now(), 'updated_at' => now()]);
    }
}
