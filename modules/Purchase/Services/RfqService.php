<?php

declare(strict_types=1);

namespace Modules\Purchase\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * "Add to RFQ" from the deficit list: each vendor has one open draft RFQ
 * collecting the items ticked for it.
 */
final class RfqService
{
    public function draftFor(int $supplierId, int $userId): int
    {
        $id = DB::table('pur_rfqs')->where('supplier_id', $supplierId)->where('status', 'draft')->orderByDesc('id')->value('id');
        if ($id !== null) {
            return (int) $id;
        }
        $currency = DB::table('inv_suppliers')->where('id', $supplierId)->value('currency_code')
            ?: (string) config('erp.default_currency', 'INR');

        return (int) DB::table('pur_rfqs')->insertGetId(['supplier_id' => $supplierId, 'currency_code' => $currency, 'created_by' => $userId]);
    }

    public function add(int $itemId, int $supplierId, string $quantity, int $userId): void
    {
        $rfqId = $this->draftFor($supplierId, $userId);
        $sort = (int) DB::table('pur_rfq_lines')->where('rfq_id', $rfqId)->max('sort') + 10;
        DB::table('pur_rfq_lines')->upsert(
            [['rfq_id' => $rfqId, 'item_id' => $itemId, 'quantity' => $quantity, 'sort' => $sort, 'updated_at' => now()]],
            ['rfq_id', 'item_id'],
            ['quantity', 'updated_at']
        );
        // remember the vendor for this item
        if (! DB::table('inv_item_suppliers')->where('item_id', $itemId)->where('supplier_id', $supplierId)->exists()) {
            DB::table('inv_item_suppliers')->insert(['item_id' => $itemId, 'supplier_id' => $supplierId]);
        }
        DB::table('pur_rfqs')->where('id', $rfqId)->update(['updated_at' => now()]);
    }

    public function remove(int $itemId, int $supplierId): void
    {
        $rfqId = DB::table('pur_rfqs')->where('supplier_id', $supplierId)->where('status', 'draft')->orderByDesc('id')->value('id');
        if ($rfqId === null) {
            throw ValidationException::withMessages(['general' => 'The RFQ for this vendor was already sent; edit it in the RFQ list.']);
        }
        DB::table('pur_rfq_lines')->where('rfq_id', $rfqId)->where('item_id', $itemId)->delete();
        if (! DB::table('pur_rfq_lines')->where('rfq_id', $rfqId)->exists()) {
            DB::table('pur_rfqs')->where('id', $rfqId)->delete();
        }
    }
}
