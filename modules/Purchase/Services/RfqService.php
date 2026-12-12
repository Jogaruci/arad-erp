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
        $id = DB::table('pur_rfqs')->where('supplier_id', $supplierId)->where('status', 'draft')->whereNull('custom_kind')->orderByDesc('id')->value('id');
        if ($id !== null) {
            return (int) $id;
        }
        $currency = DB::table('inv_suppliers')->where('id', $supplierId)->value('currency_code')
            ?: (string) config('erp.default_currency', 'INR');

        return (int) DB::table('pur_rfqs')->insertGetId(['supplier_id' => $supplierId, 'currency_code' => $currency, 'created_by' => $userId,
            'issued_by' => PoService::issuer($userId) ?: null]);
    }

    /** shortage of the item now (what an RFQ line has to cover); null = not in the deficit */
    public static function shortage(int $itemId): ?string
    {
        $v = DB::table('pur_deficit')->where('item_id', $itemId)->value('shortage');

        return $v === null ? null : (string) $v;
    }

    public function add(int $itemId, int $supplierId, string $quantity, int $userId): void
    {
        $rfqId = $this->draftFor($supplierId, $userId);
        $sort = (int) DB::table('pur_rfq_lines')->where('rfq_id', $rfqId)->max('sort') + 10;
        $needed = self::shortage($itemId) ?? $quantity;   // a later bigger shortage = RE-RFQ
        DB::table('pur_rfq_lines')->upsert(
            [['rfq_id' => $rfqId, 'item_id' => $itemId, 'quantity' => $quantity, 'needed_quantity' => $needed, 'sort' => $sort, 'updated_at' => now()]],
            ['rfq_id', 'item_id'],
            ['quantity', 'needed_quantity', 'updated_at']
        );
        // remember the vendor for this item
        if (! DB::table('inv_item_suppliers')->where('item_id', $itemId)->where('supplier_id', $supplierId)->exists()) {
            DB::table('inv_item_suppliers')->insert(['item_id' => $itemId, 'supplier_id' => $supplierId]);
        }
        DB::table('pur_rfqs')->where('id', $rfqId)->update(['updated_at' => now()]);
    }

    /**
     * RE-RFQ: the shortage grew after the item was put into RFQs. The open RFQ lines get the new quantity
     * (at least the vendor's MOQ); a sent / quoted RFQ goes back to draft to be sent again.
     *
     * @return list<string> numbers of the RFQs changed
     */
    public function requote(int $itemId, string $quantity, int $userId): array
    {
        $needed = self::shortage($itemId) ?? $quantity;
        $lines = DB::table('pur_rfq_lines as rl')->join('pur_rfqs as r', 'r.id', '=', 'rl.rfq_id')
            ->where('rl.item_id', $itemId)->whereIn('r.status', ['draft', 'sent', 'quoted'])
            ->get(['rl.id', 'r.id as rfq_id', 'r.number', 'r.status', 'r.supplier_id']);
        $numbers = [];
        foreach ($lines as $l) {
            $moq = (float) (DB::table('inv_item_suppliers')->where('item_id', $itemId)->where('supplier_id', $l->supplier_id)->max('moq') ?? 0);
            DB::table('pur_rfq_lines')->where('id', $l->id)->update([
                'quantity' => sprintf('%.4F', max((float) $quantity, $moq)), 'needed_quantity' => $needed, 'updated_at' => now(),
            ]);
            if ($l->status !== 'draft') {
                DB::table('pur_rfqs')->where('id', $l->rfq_id)->update(['status' => 'draft', 'updated_at' => now()]);
            }
            $numbers[] = $l->number;
        }

        return $numbers;
    }

    public function remove(int $itemId, int $supplierId): void
    {
        $rfqId = DB::table('pur_rfqs')->where('supplier_id', $supplierId)->where('status', 'draft')->whereNull('custom_kind')->orderByDesc('id')->value('id');
        if ($rfqId === null) {
            throw ValidationException::withMessages(['general' => 'The RFQ for this vendor was already sent; edit it in the RFQ list.']);
        }
        DB::table('pur_rfq_lines')->where('rfq_id', $rfqId)->where('item_id', $itemId)->delete();
        if (! DB::table('pur_rfq_lines')->where('rfq_id', $rfqId)->exists()) {
            DB::table('pur_rfqs')->where('id', $rfqId)->delete();
        }
    }
}
