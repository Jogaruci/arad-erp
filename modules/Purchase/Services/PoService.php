<?php

declare(strict_types=1);

namespace Modules\Purchase\Services;

use App\Core\Support\Settings;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Purchase orders: created from a quoted RFQ (or empty for a vendor), approval, purchase prices.
 *
 * Approval: a user with "purchase.po.approve" (head of purchase, admin) approves – also own orders.
 * Others send the order for approval. When someone without the approval right changes an approved
 * (or sent) order, it goes back to "waiting for approval"; changes by an approver keep the approval.
 */
final class PoService
{
    public const STATUSES = [
        'draft' => 'Draft',
        'pending_approval' => 'Waiting for approval',
        'approved' => 'Approved',
        'sent' => 'Sent to vendor',
        'partial' => 'Partly received',
        'received' => 'Received',
        'closed' => 'Closed',
        'cancelled' => 'Cancelled',
    ];

    /** statuses in which lines and header can still be changed */
    public const EDITABLE = ['draft', 'pending_approval', 'approved', 'sent'];

    public function event(int $poId, string $event, ?string $note, ?int $userId): void
    {
        DB::table('pur_po_events')->insert(['po_id' => $poId, 'event' => $event, 'note' => $note, 'user_id' => $userId]);
    }

    /** New empty draft for a vendor, with the vendor's defaults. */
    /** "Name · phone · e-mail" of a user (phone from the HR employee record), printed under ATTN as "Issued by". */
    public static function issuer(int $userId): string
    {
        $u = DB::table('users as u')->leftJoin('hr_employees as e', 'e.user_id', '=', 'u.id')->where('u.id', $userId)
            ->first(['u.name', 'u.email', 'e.phone', 'e.email as work_email']);

        return $u ? implode(' · ', array_filter([trim((string) $u->name), trim((string) $u->phone), trim((string) ($u->work_email ?: $u->email))])) : '';
    }

    public function createDraft(int $supplierId, ?string $currency, int $userId, ?int $rfqId = null, ?string $customKind = null): int
    {
        $issuer = $rfqId ? (string) DB::table('pur_rfqs')->where('id', $rfqId)->value('issued_by') : '';
        $v = DB::table('inv_suppliers')->where('id', $supplierId)->first(['currency_code', 'shipping_mode', 'freight_by', 'payment_terms', 'lead_time_days']);
        $id = (int) DB::table('pur_pos')->insertGetId([
            'supplier_id' => $supplierId,
            'rfq_id' => $rfqId,
            'custom_kind' => $customKind,
            'currency_code' => $currency ?: ($v->currency_code ?: 'INR'),
            'order_date' => now()->toDateString(),
            'due_date' => $v->lead_time_days ? now()->addDays((int) $v->lead_time_days)->toDateString() : null,
            'shipping_mode' => $v->shipping_mode,
            'freight_by' => $v->freight_by,
            'tax_note' => (string) Settings::get('purchase', 'po.default_tax_note', 'Exclusive') ?: 'Exclusive',
            'payment_terms' => $v->payment_terms ?: ((string) Settings::get('purchase', 'po.default_terms', '') ?: null),
            'prepared_by' => $userId,
            'issued_by' => $issuer !== '' ? $issuer : (self::issuer($userId) ?: null),
        ]);
        $this->event($id, 'created', null, $userId);

        return $id;
    }

    /**
     * Selected, priced RFQ lines → the vendor's open draft PO in the same currency (or a new one).
     * Returns the PO id.
     */
    public function fromRfq(object $rfq, int $userId, bool $separate = false): int
    {
        $lines = DB::table('pur_rfq_lines')->where('rfq_id', $rfq->id)->where('is_selected', true)->orderBy('sort')->orderBy('id')->get();
        if ($lines->isEmpty()) {
            throw ValidationException::withMessages(['general' => 'No line is selected for the PO.']);
        }
        $noPrice = $lines->whereNull('unit_price')->count();
        if ($noPrice) {
            throw ValidationException::withMessages(['general' => "{$noPrice} selected line(s) have no price. Enter the quoted prices or untick them."]);
        }

        // $separate: always a new PO (an order placed in the vendor's web shop); a custom RFQ always gets its own custom PO
        $custom = ($rfq->custom_kind ?? null) !== null;
        if ($custom) {
            CustomOrder::requireVendor($rfq);
        }
        $poId = $separate || $custom ? null : DB::table('pur_pos')->where('supplier_id', $rfq->supplier_id)->where('currency_code', $rfq->currency_code)
            ->where('status', 'draft')->whereNull('custom_kind')->orderByDesc('id')->value('id');
        $poId = $poId !== null ? (int) $poId : $this->createDraft((int) $rfq->supplier_id, $rfq->currency_code, $userId, (int) $rfq->id, $rfq->custom_kind ?? null);

        $sort = (int) DB::table('pur_po_lines')->where('po_id', $poId)->max('sort');
        foreach ($lines as $l) {
            $existing = $l->item_id === null ? null : DB::table('pur_po_lines')->where('po_id', $poId)->where('item_id', $l->item_id)->first(['id', 'quantity']);
            if ($existing) {
                DB::table('pur_po_lines')->where('id', $existing->id)->update([
                    'quantity' => DB::raw('quantity + ' . sprintf('%.4F', (float) $l->quantity)),
                    'unit_price' => $l->unit_price,
                    'rfq_line_id' => $l->id,
                    'updated_at' => now(),
                ]);
            } else {
                $sort += 10;
                DB::table('pur_po_lines')->insert([
                    'po_id' => $poId, 'item_id' => $l->item_id, 'description' => $l->description, 'unit' => $l->unit, 'rfq_line_id' => $l->id, 'quantity' => $l->quantity,
                    'unit_price' => $l->unit_price, 'note' => $l->note, 'sort' => $sort,
                ]);
            }
        }
        DB::table('pur_rfqs')->where('id', $rfq->id)->update(['status' => 'converted', 'updated_at' => now()]);
        CustomOrder::closeRequests((int) $rfq->id, $userId);
        DB::table('pur_pos')->where('id', $poId)->update(['updated_at' => now()]);
        $this->event($poId, 'from_rfq', "{$rfq->number}: " . $lines->count() . ' line(s)', $userId);

        return $poId;
    }

    /**
     * Approved prices become the purchase price of the items: vendor price history
     * (source purchase_order) and – through the Finance trigger – the item's cost price (approved, black).
     */
    public function recordPrices(object $po, int $userId): void
    {
        // custom lines (text, no item) have no purchase price to remember
        $lines = DB::table('pur_po_lines')->where('po_id', $po->id)->whereNotNull('item_id')->get(['item_id', 'unit_price', 'quantity']);
        foreach ($lines as $l) {
            $link = DB::table('inv_item_suppliers')->where('item_id', $l->item_id)->where('supplier_id', $po->supplier_id)->orderBy('id')->value('id');
            if ($link === null) {
                $link = DB::table('inv_item_suppliers')->insertGetId(['item_id' => $l->item_id, 'supplier_id' => $po->supplier_id]);
            }
            DB::table('inv_supplier_prices')->insert([
                'item_supplier_id' => $link,
                'price' => $l->unit_price,
                'currency_code' => $po->currency_code,
                'quantity_break' => max(1, (float) $l->quantity),
                'price_date' => now()->toDateString(),
                'source' => 'purchase_order',
                'source_ref' => $po->number,
                'created_by' => $userId,
            ]);
        }
    }

    public function totals(int $poId, float $shipping): array
    {
        $sub = (float) DB::table('pur_po_lines')->where('po_id', $poId)->sum(DB::raw('quantity * unit_price'));

        return ['subtotal' => round($sub, 2), 'shipping' => round($shipping, 2), 'total' => round($sub + $shipping, 2)];
    }
}
