<?php

declare(strict_types=1);

namespace Modules\Sales\Services;

use App\Core\Support\Settings;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Modules\Sales\Services\Crm\Leads;

/**
 * Quotations and proforma invoices: settings, totals with GST, who sees them, the document for the PDF.
 *
 * GST: same state as the company = CGST + SGST (half of the rate each), another state = IGST,
 * export (customer abroad) = no GST.
 */
final class Quotes
{
    public const KINDS = ['quotation' => 'Quotation', 'pi' => 'Proforma invoice'];

    public const STATUSES = ['draft' => 'Draft', 'sent' => 'Sent', 'accepted' => 'Accepted', 'rejected' => 'Rejected',
        'superseded' => 'Replaced by a newer revision', 'cancelled' => 'Cancelled'];

    public const TAX_MODES = ['intra' => 'GST in the same state (CGST + SGST)', 'inter' => 'GST to another state (IGST)',
        'export' => 'Export (no GST)', 'none' => 'No tax'];

    public const DEFAULTS = [
        'home_state' => '',                 // state of the company (for CGST + SGST vs IGST)
        'tax_percent' => 18.0,
        'validity_days' => 30,
        'quote_terms' => "Prices are ex-works, packing included.\nGST extra as applicable.\nDelivery: as per the lead time above, after the order confirmation.\nThis quotation is valid until the date above.",
        'quote_payment_terms' => '100% advance',
        'pi_terms' => "Goods will be dispatched after the receipt of the payment.\nPlease quote the PI number with the payment.",
        'pi_payment_terms' => '100% advance against this proforma invoice',
        'delivery_terms' => 'Ex-works',
        'bank_details' => '',
    ];

    /** @return array<string, mixed> */
    public static function settings(): array
    {
        $s = array_merge(self::DEFAULTS, (array) Settings::get('sales', 'quotes', []));
        $s['tax_percent'] = (float) $s['tax_percent'];
        $s['validity_days'] = max(1, (int) $s['validity_days']);

        return $s;
    }

    /** Bank details for a new proforma invoice: the sales settings, otherwise the bank account of Company settings. */
    public static function bankDetails(): string
    {
        $own = trim((string) self::settings()['bank_details']);

        return $own !== '' ? $own : \App\Core\Support\CompanyFields::bankBlock(Settings::company());
    }

    public static function saveSettings(array $values, ?int $userId): void
    {
        Settings::put('sales', 'quotes', array_intersect_key(array_merge(self::settings(), $values), self::DEFAULTS), $userId);
    }

    public static function defaultTaxMode(?string $country, ?string $state): string
    {
        if ($country !== null && $country !== '' && strtoupper($country) !== 'IN') {
            return 'export';
        }
        $home = mb_strtolower(trim((string) self::settings()['home_state']));
        if ($home === '' || trim((string) $state) === '') {
            return 'intra';
        }

        return mb_strtolower(trim((string) $state)) === $home ? 'intra' : 'inter';
    }

    /**
     * @param iterable<array|object> $lines quantity, unit_price, discount_percent, tax_percent
     * @return array{lines: list<array{net: float, tax: float, gross: float}>, subtotal: float, discount: float, taxable: float,
     *               taxes: list<array{label: string, amount: float}>, tax_total: float, total: float}
     */
    public static function totals(iterable $lines, string $mode): array
    {
        $g = fn ($l, $k) => (float) (is_array($l) ? ($l[$k] ?? 0) : ($l->{$k} ?? 0));
        $out = [];
        $subtotal = $discount = $taxable = 0.0;
        $byRate = [];
        foreach ($lines as $l) {
            $gross = round($g($l, 'quantity') * $g($l, 'unit_price'), 2);
            $net = round($gross * (1 - $g($l, 'discount_percent') / 100), 2);
            $rate = in_array($mode, ['intra', 'inter'], true) ? $g($l, 'tax_percent') : 0.0;
            $tax = round($net * $rate / 100, 2);
            $subtotal += $gross;
            $discount += $gross - $net;
            $taxable += $net;
            if ($rate > 0) {
                $key = rtrim(rtrim(number_format($rate, 2, '.', ''), '0'), '.');
                $byRate[$key] = ($byRate[$key] ?? 0) + $net;
            }
            $out[] = ['gross' => $gross, 'net' => $net, 'tax' => $tax];
        }
        $taxes = [];
        $taxTotal = 0.0;
        ksort($byRate, SORT_NUMERIC);
        foreach ($byRate as $rate => $base) {
            if ($mode === 'intra') {
                $half = round($base * (float) $rate / 200, 2);
                $hr = rtrim(rtrim(number_format((float) $rate / 2, 2, '.', ''), '0'), '.');
                $taxes[] = ['label' => "CGST {$hr} %", 'amount' => $half];
                $taxes[] = ['label' => "SGST {$hr} %", 'amount' => $half];
                $taxTotal += 2 * $half;
            } else {
                $amount = round($base * (float) $rate / 100, 2);
                $taxes[] = ['label' => "IGST {$rate} %", 'amount' => $amount];
                $taxTotal += $amount;
            }
        }

        return ['lines' => $out, 'subtotal' => round($subtotal, 2), 'discount' => round($discount, 2), 'taxable' => round($taxable, 2),
            'taxes' => $taxes, 'tax_total' => round($taxTotal, 2), 'total' => round($taxable + $taxTotal, 2)];
    }

    public static function label(object $q): string
    {
        return $q->number . ((int) $q->revision > 1 ? ' R' . $q->revision : '');
    }

    // ------------------------------------------------------------------ who sees / changes

    /** Quotations the user may see (alias "q"): the sales manager all, others own ones and those of leads they see. */
    public static function scope(Builder $query, object $user): Builder
    {
        if (Leads::isManager($user)) {
            return $query;
        }
        $leads = Leads::scope(DB::table('crm_leads as l'), $user)->select('l.id');

        return $query->where(fn ($w) => $w->where('q.created_by', $user->id)->orWhereIn('q.lead_id', $leads));
    }

    public static function canSee(object $user, object $q): bool
    {
        return self::scope(DB::table('sal_quotations as q')->where('q.id', $q->id), $user)->exists();
    }

    public static function canEdit(object $user, object $q): bool
    {
        if (Leads::isManager($user)) {
            return true;
        }
        if (! $user->can('sales.crm.use')) {
            return false;
        }
        if ((int) $q->created_by === (int) $user->id) {
            return true;
        }
        $lead = $q->lead_id ? DB::table('crm_leads')->where('id', $q->lead_id)->first() : null;

        return $lead !== null && Leads::canEdit($user, $lead);
    }

    // ------------------------------------------------------------------ amount in words (lakh / crore for INR)

    public static function words(float $amount, string $currency): string
    {
        $whole = (int) floor($amount + 0.0000001);
        $fraction = (int) round(($amount - $whole) * 100);
        $names = ['INR' => ['Rupees', 'Paise'], 'USD' => ['US Dollars', 'Cents'], 'EUR' => ['Euro', 'Cents'], 'GBP' => ['Pounds', 'Pence']];
        [$main, $sub] = $names[$currency] ?? [$currency, 'Cents'];
        $text = $main . ' ' . ($currency === 'INR' ? self::indian($whole) : self::western($whole));
        if ($fraction > 0) {
            $text .= ' and ' . self::western($fraction) . ' ' . $sub;
        }

        return $text . ' Only';
    }

    private static function small(int $n): string
    {
        $ones = ['Zero', 'One', 'Two', 'Three', 'Four', 'Five', 'Six', 'Seven', 'Eight', 'Nine', 'Ten', 'Eleven', 'Twelve', 'Thirteen',
            'Fourteen', 'Fifteen', 'Sixteen', 'Seventeen', 'Eighteen', 'Nineteen'];
        $tens = ['', '', 'Twenty', 'Thirty', 'Forty', 'Fifty', 'Sixty', 'Seventy', 'Eighty', 'Ninety'];
        if ($n < 20) {
            return $ones[$n];
        }
        if ($n < 100) {
            return $tens[intdiv($n, 10)] . ($n % 10 ? ' ' . $ones[$n % 10] : '');
        }

        return $ones[intdiv($n, 100)] . ' Hundred' . ($n % 100 ? ' ' . self::small($n % 100) : '');
    }

    private static function indian(int $n): string
    {
        if ($n < 1000) {
            return self::small($n);
        }
        foreach ([10000000 => 'Crore', 100000 => 'Lakh', 1000 => 'Thousand'] as $value => $name) {
            if ($n >= $value) {
                return self::indian(intdiv($n, $value)) . ' ' . $name . ($n % $value ? ' ' . self::indian($n % $value) : '');
            }
        }

        return (string) $n;
    }

    private static function western(int $n): string
    {
        if ($n < 1000) {
            return self::small($n);
        }
        foreach ([1000000000 => 'Billion', 1000000 => 'Million', 1000 => 'Thousand'] as $value => $name) {
            if ($n >= $value) {
                return self::western(intdiv($n, $value)) . ' ' . $name . ($n % $value ? ' ' . self::western($n % $value) : '');
            }
        }

        return (string) $n;
    }

    /** 12,34,567.00 for INR (Indian grouping), 1,234,567.00 for other currencies. */
    public static function money(float $v, string $currency = 'INR'): string
    {
        if ($currency !== 'INR') {
            return number_format($v, 2, '.', ',');
        }
        $neg = $v < 0;
        [$int, $dec] = explode('.', number_format(abs($v), 2, '.', ''));
        $last3 = substr($int, -3);
        $rest = substr($int, 0, -3);
        $grouped = $rest !== '' ? preg_replace('/\B(?=(\d{2})+(?!\d))/', ',', $rest) . ',' . $last3 : $last3;

        return ($neg ? '-' : '') . $grouped . '.' . $dec;
    }
}
