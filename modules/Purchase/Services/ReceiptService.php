<?php

declare(strict_types=1);

namespace Modules\Purchase\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Receipt notes (RN) and returns.
 *
 *  - Purchase makes an RN from a PO (after payment): the lines get what is still to come.
 *  - Production counts the goods and confirms: good = counted − rejected goes into the main
 *    warehouse (stock movement "receipt"), the PO lines count it as received.
 *    More than ordered is fine – the surplus goes to stock too.
 *  - Rejected (bad) pieces never enter stock: they go on a return to the vendor (draft),
 *    and stay open on the PO, so a replacement can be received with a new RN.
 */
final class ReceiptService
{
    public const STATUSES = ['draft' => 'Draft', 'checking' => 'Waiting for check', 'confirmed' => 'Received', 'cancelled' => 'Cancelled'];

    public const RETURN_STATUSES = ['draft' => 'Draft', 'sent' => 'Sent to vendor', 'closed' => 'Closed', 'cancelled' => 'Cancelled'];

    public const RESOLUTIONS = ['replacement' => 'Replacement', 'credit_note' => 'Credit note', 'refund' => 'Refund', 'none' => 'No compensation'];

    /** PO statuses from which goods can be received */
    public const RECEIVABLE = ['approved', 'sent', 'partial'];

    /** Still to come per PO line: ordered − received − on open RNs. @return array<int, float> po_line_id => qty */
    public function remaining(int $poId, ?int $exceptReceiptId = null): array
    {
        $rows = DB::table('pur_po_lines as pl')->where('pl.po_id', $poId)
            ->get(['pl.id', 'pl.quantity', 'pl.received_quantity',
                DB::raw('(SELECT COALESCE(sum(rl.expected_quantity), 0) FROM pur_receipt_lines rl JOIN pur_receipts r ON r.id = rl.receipt_id
                          WHERE rl.po_line_id = pl.id AND r.status IN (\'draft\', \'checking\')' . ($exceptReceiptId ? ' AND r.id <> ' . (int) $exceptReceiptId : '') . ') AS pending')]);
        $out = [];
        foreach ($rows as $r) {
            $out[(int) $r->id] = max(0.0, (float) $r->quantity - (float) $r->received_quantity - (float) $r->pending);
        }

        return $out;
    }

    public function createFromPo(object $po, int $userId): int
    {
        if (! in_array($po->status, self::RECEIVABLE, true)) {
            throw ValidationException::withMessages(['general' => 'Goods can be received only for an approved or sent PO.']);
        }
        $warehouse = DB::table('inv_warehouses')->where('is_default', true)->value('id')
            ?? DB::table('inv_warehouses')->where('is_active', true)->orderBy('sort')->orderBy('id')->value('id');
        if ($warehouse === null) {
            throw ValidationException::withMessages(['general' => 'There is no warehouse. Add one in Inventory settings.']);
        }
        $remaining = array_filter($this->remaining((int) $po->id), fn ($q) => $q > 1e-9);
        if ($remaining === []) {
            throw ValidationException::withMessages(['general' => 'Everything of this PO is already received or on an open receipt note.']);
        }

        $id = (int) DB::table('pur_receipts')->insertGetId([
            'po_id' => $po->id, 'supplier_id' => $po->supplier_id, 'warehouse_id' => $warehouse, 'created_by' => $userId,
        ]);
        $lines = DB::table('pur_po_lines')->whereIn('id', array_keys($remaining))->orderBy('sort')->orderBy('id')->get(['id', 'item_id', 'description', 'unit']);
        foreach ($lines as $i => $l) {
            DB::table('pur_receipt_lines')->insert([
                'receipt_id' => $id, 'po_line_id' => $l->id, 'item_id' => $l->item_id, 'description' => $l->description, 'unit' => $l->unit,
                'expected_quantity' => sprintf('%.4F', $remaining[(int) $l->id]), 'sort' => ($i + 1) * 10,
            ]);
        }

        return $id;
    }

    /**
     * Production's confirmation.
     *
     * @param array<int, array{counted: float, rejected: float, note: ?string}> $counts by receipt line id
     * @return array{accepted: float, rejected: float, return_id: ?int}
     */
    public function confirm(object $receipt, array $counts, ?string $note, int $userId): array
    {
        $lines = DB::table('pur_receipt_lines')->where('receipt_id', $receipt->id)->orderBy('sort')->get();
        $po = DB::table('pur_pos')->where('id', $receipt->po_id)->first(['id', 'number', 'status']);
        $acceptedTotal = 0.0;
        $rejectedLines = [];

        foreach ($lines as $l) {
            $c = $counts[(int) $l->id] ?? null;
            if ($c === null) {
                throw ValidationException::withMessages(['general' => 'Enter the counted quantity of every line (0 if nothing came).']);
            }
            $counted = (float) $c['counted'];
            $rejected = (float) $c['rejected'];
            if ($rejected > $counted + 1e-9) {
                throw ValidationException::withMessages(['general' => 'Rejected cannot be more than counted.']);
            }
            $accepted = $counted - $rejected;
            DB::table('pur_receipt_lines')->where('id', $l->id)->update([
                'counted_quantity' => sprintf('%.4F', $counted), 'rejected_quantity' => sprintf('%.4F', $rejected),
                'note' => ($c['note'] ?? '') !== '' ? $c['note'] : $l->note,
            ]);
            if ($accepted > 1e-9) {
                // custom goods (no Inventory item) are received without stock
                if ($l->item_id !== null) {
                    DB::table('inv_stock_movements')->insert([
                        'item_id' => $l->item_id, 'warehouse_id' => $receipt->warehouse_id, 'quantity' => sprintf('%.4F', $accepted),
                        'movement_type' => 'receipt', 'reference_type' => 'receipt_note', 'reference_id' => $receipt->id,
                        'note' => "{$receipt->number} · {$po->number}", 'user_id' => $userId,
                    ]);
                }
                if ($l->po_line_id) {
                    DB::table('pur_po_lines')->where('id', $l->po_line_id)
                        ->update(['received_quantity' => DB::raw('received_quantity + ' . sprintf('%.4F', $accepted)), 'updated_at' => now()]);
                }
                $acceptedTotal += $accepted;
            }
            if ($rejected > 1e-9) {
                $rejectedLines[] = ['line' => $l, 'quantity' => $rejected, 'reason' => ($c['note'] ?? '') !== '' ? $c['note'] : 'Rejected at receipt'];
            }
        }

        DB::table('pur_receipts')->where('id', $receipt->id)->update([
            'status' => 'confirmed', 'confirmed_by' => $userId, 'confirmed_at' => now(), 'check_note' => $note, 'updated_at' => now(),
        ]);

        // PO: everything in? otherwise partly received
        $open = DB::table('pur_po_lines')->where('po_id', $po->id)->whereRaw('received_quantity < quantity')->exists();
        $newStatus = $open ? 'partial' : 'received';
        if ($po->status !== $newStatus) {
            DB::table('pur_pos')->where('id', $po->id)->update(['status' => $newStatus, 'updated_at' => now()]);
        }
        DB::table('pur_po_events')->insert(['po_id' => $po->id, 'event' => 'received', 'user_id' => $userId,
            'note' => $receipt->number . ': ' . $this->plain($acceptedTotal) . ' good' . ($rejectedLines ? ', ' . $this->plain(array_sum(array_column($rejectedLines, 'quantity'))) . ' rejected' : '')]);

        $returnId = null;
        if ($rejectedLines !== []) {
            $returnId = (int) DB::table('pur_returns')->insertGetId([
                'receipt_id' => $receipt->id, 'po_id' => $po->id, 'supplier_id' => $receipt->supplier_id, 'created_by' => $userId,
                'notes' => "Rejected at receipt {$receipt->number} (PO {$po->number}).",
            ]);
            foreach ($rejectedLines as $i => $r) {
                DB::table('pur_return_lines')->insert([
                    'return_id' => $returnId, 'receipt_line_id' => $r['line']->id, 'item_id' => $r['line']->item_id,
                    'description' => $r['line']->description, 'unit' => $r['line']->unit,
                    'quantity' => sprintf('%.4F', $r['quantity']), 'reason' => $r['reason'], 'sort' => ($i + 1) * 10,
                ]);
            }
        }

        return ['accepted' => $acceptedTotal, 'rejected' => array_sum(array_column($rejectedLines, 'quantity')), 'return_id' => $returnId];
    }

    private function plain(float $v): string
    {
        return rtrim(rtrim(number_format($v, 4, '.', ''), '0'), '.');
    }
}
