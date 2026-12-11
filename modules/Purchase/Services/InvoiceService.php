<?php

declare(strict_types=1);

namespace Modules\Purchase\Services;

use App\Core\Support\Settings;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Vendor invoices: prefilled from a PO, checked against the PO (price, ordered quantity)
 * and the receipt notes (received quantity), payments.
 *
 * Tax: the whole GST rate per line; "cgst_sgst" splits it in half (same state),
 * "igst" keeps it whole (other state), "none" for imports (customs are paid separately).
 */
final class InvoiceService
{
    public const STATUSES = ['draft' => 'Draft', 'verified' => 'Verified (to pay)', 'paid' => 'Paid', 'cancelled' => 'Cancelled'];

    public const TAX_MODES = ['cgst_sgst' => 'CGST + SGST (same state)', 'igst' => 'IGST (other state)', 'none' => 'No GST (import / exempt)'];

    /** Tax mode from the vendor's country and GSTIN state code vs ours. */
    public function defaultTaxMode(object $vendor): string
    {
        if (($vendor->country ?? 'IN') !== 'IN') {
            return 'none';
        }
        $company = Settings::company();
        $ours = substr(preg_replace('/\s+/', '', (string) ($company['delivery_gstin'] ?: $company['gstin'])), 0, 2);
        $theirs = substr(preg_replace('/\s+/', '', (string) $vendor->tax_id), 0, 2);
        if (ctype_digit($ours) && ctype_digit($theirs)) {
            return $ours === $theirs ? 'cgst_sgst' : 'igst';
        }

        return 'igst';
    }

    public function defaultRate(string $taxMode): float
    {
        return $taxMode === 'none' ? 0.0 : (float) Settings::get('purchase', 'invoice.default_gst_rate', 18);
    }

    /** Quantities already on other (not cancelled) invoices per PO line. @return array<int, float> */
    public function invoicedQuantities(int $poId, ?int $exceptInvoiceId = null): array
    {
        $q = DB::table('pur_invoice_lines as l')->join('pur_invoices as i', 'i.id', '=', 'l.invoice_id')
            ->join('pur_po_lines as pl', 'pl.id', '=', 'l.po_line_id')
            ->where('pl.po_id', $poId)->where('i.status', '<>', 'cancelled');
        if ($exceptInvoiceId) {
            $q->where('i.id', '<>', $exceptInvoiceId);
        }

        return $q->groupBy('l.po_line_id')->selectRaw('l.po_line_id, sum(l.quantity) AS q')->pluck('q', 'po_line_id')
            ->map(fn ($v) => (float) $v)->all();
    }

    /** Draft invoice from a PO: what is ordered and not invoiced yet, at the PO price. */
    public function createFromPo(object $po, string $vendorInvoiceNo, string $invoiceDate, int $userId): int
    {
        $vendor = DB::table('inv_suppliers')->where('id', $po->supplier_id)->first(['id', 'country', 'tax_id', 'payment_terms']);
        $mode = $this->defaultTaxMode($vendor);
        $rate = $this->defaultRate($mode);
        $invoiced = $this->invoicedQuantities((int) $po->id);
        $lines = DB::table('pur_po_lines')->where('po_id', $po->id)->orderBy('sort')->orderBy('id')->get(['id', 'item_id', 'description', 'quantity', 'unit_price']);

        $id = (int) DB::table('pur_invoices')->insertGetId([
            'supplier_id' => $po->supplier_id, 'po_id' => $po->id, 'vendor_invoice_no' => $vendorInvoiceNo, 'invoice_date' => $invoiceDate,
            'currency_code' => $po->currency_code, 'tax_mode' => $mode, 'created_by' => $userId,
            'shipping_cost' => DB::table('pur_invoices')->where('po_id', $po->id)->where('status', '<>', 'cancelled')->exists() ? 0 : $po->shipping_cost,
        ]);
        $sort = 0;
        foreach ($lines as $l) {
            $open = (float) $l->quantity - ($invoiced[(int) $l->id] ?? 0.0);
            if ($open <= 1e-9) {
                continue;
            }
            $sort += 10;
            DB::table('pur_invoice_lines')->insert([
                'invoice_id' => $id, 'po_line_id' => $l->id, 'item_id' => $l->item_id, 'description' => $l->item_id ? null : $l->description, 'quantity' => sprintf('%.4F', $open),
                'unit_price' => $l->unit_price, 'tax_rate' => $rate, 'sort' => $sort,
            ]);
        }
        $this->recalculate($id);

        return $id;
    }

    /** Subtotal, tax and total from the lines (rounded to 2 decimals). */
    public function recalculate(int $invoiceId): void
    {
        $inv = DB::table('pur_invoices')->where('id', $invoiceId)->first(['tax_mode', 'shipping_cost', 'other_charges']);
        $sub = 0.0;
        $tax = 0.0;
        foreach (DB::table('pur_invoice_lines')->where('invoice_id', $invoiceId)->get(['quantity', 'unit_price', 'tax_rate']) as $l) {
            $amount = (float) $l->quantity * (float) $l->unit_price;
            $sub += $amount;
            if ($inv->tax_mode !== 'none') {
                $tax += $amount * (float) $l->tax_rate / 100;
            }
        }
        $sub = round($sub, 2);
        $tax = round($tax, 2);
        DB::table('pur_invoices')->where('id', $invoiceId)->update([
            'subtotal' => $sub, 'tax_amount' => $tax,
            'total' => round($sub + $tax + (float) $inv->shipping_cost + (float) $inv->other_charges, 2),
        ]);
    }

    /** Paid amount from the payments; status paid / verified. */
    public function refreshPaid(int $invoiceId): void
    {
        $paid = round((float) DB::table('pur_invoice_payments')->where('invoice_id', $invoiceId)->sum('amount'), 2);
        $inv = DB::table('pur_invoices')->where('id', $invoiceId)->first(['status', 'total']);
        $status = $inv->status;
        if (in_array($status, ['verified', 'paid'], true)) {
            $status = $paid >= (float) $inv->total - 0.005 ? 'paid' : 'verified';
        }
        DB::table('pur_invoices')->where('id', $invoiceId)->update(['paid_amount' => $paid, 'status' => $status, 'updated_at' => now()]);
    }

    /**
     * Differences against the PO and the receipts, per line.
     *
     * @return list<string> warnings for the whole invoice
     */
    public function check(int $invoiceId): array
    {
        $inv = DB::table('pur_invoices')->where('id', $invoiceId)->first();
        $warnings = [];
        if ($inv->po_id) {
            $po = DB::table('pur_pos')->where('id', $inv->po_id)->first(['currency_code', 'number']);
            if ($po && $po->currency_code !== $inv->currency_code) {
                $warnings[] = "Currency {$inv->currency_code} differs from the PO ({$po->currency_code}).";
            }
        }
        foreach ($this->lineChecks($invoiceId) as $c) {
            foreach ($c['flags'] as $f) {
                $warnings[] = ($c['label'] ?? 'Line') . ': ' . $f;
            }
        }

        return $warnings;
    }

    /** @return list<array{id: int, label: string, flags: list<string>}> */
    public function lineChecks(int $invoiceId): array
    {
        $inv = DB::table('pur_invoices')->where('id', $invoiceId)->first(['po_id']);
        $others = $inv->po_id ? $this->invoicedQuantities((int) $inv->po_id, $invoiceId) : [];
        $rows = DB::table('pur_invoice_lines as l')->leftJoin('pur_po_lines as pl', 'pl.id', '=', 'l.po_line_id')
            ->leftJoin('inv_items as i', 'i.id', '=', 'l.item_id')
            ->where('l.invoice_id', $invoiceId)->orderBy('l.sort')
            ->get(['l.id', 'l.po_line_id', 'l.quantity', 'l.unit_price', 'pl.quantity as ordered', 'pl.received_quantity as received', 'pl.unit_price as po_price',
                'i.part_number', 'i.code', 'l.description']);
        $out = [];
        foreach ($rows as $r) {
            $flags = [];
            if ($r->po_line_id) {
                $total = (float) $r->quantity + ($others[(int) $r->po_line_id] ?? 0.0);
                if ($total > (float) $r->ordered + 1e-9) {
                    $flags[] = 'invoiced ' . $this->plain($total) . ' > ordered ' . $this->plain((float) $r->ordered);
                }
                if ($total > (float) $r->received + 1e-9) {
                    $flags[] = 'received only ' . $this->plain((float) $r->received);
                }
                if (abs((float) $r->unit_price - (float) $r->po_price) > 0.000001) {
                    $flags[] = 'price ' . $this->plain((float) $r->unit_price) . ' ≠ PO ' . $this->plain((float) $r->po_price);
                }
            } elseif ($inv->po_id) {
                $flags[] = 'not on the PO';
            }
            $out[] = ['id' => (int) $r->id, 'label' => $r->part_number ?: ($r->code ?: (string) $r->description), 'flags' => $flags];
        }

        return $out;
    }

    public function plain(float $v): string
    {
        return rtrim(rtrim(number_format($v, 4, '.', ''), '0'), '.');
    }

    public function guardDuplicate(int $supplierId, string $vendorNo, ?int $exceptId = null): void
    {
        $q = DB::table('pur_invoices')->where('supplier_id', $supplierId)->where('status', '<>', 'cancelled')
            ->whereRaw('lower(trim(vendor_invoice_no)) = lower(trim(?))', [$vendorNo]);
        if ($exceptId) {
            $q->where('id', '<>', $exceptId);
        }
        $dup = $q->value('number');
        if ($dup) {
            throw ValidationException::withMessages(['vendor_invoice_no' => "This vendor invoice is already entered as {$dup}."]);
        }
    }
}
