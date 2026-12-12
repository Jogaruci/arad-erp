<?php

declare(strict_types=1);

namespace Modules\Purchase\Services;

use App\Core\Support\Settings;

/**
 * A4 documents (RFQ, PO) as HTML, printed / saved as PDF by the browser.
 * Layout follows the company's existing purchase order.
 */
final class DocumentHtml
{
    /**
     * @param array{
     *   title: string, meta: array<string, string>, vendor: object, contact: ?object,
     *   lines: list<array{product: string, sub: string, qty: string, unit: string, price: string, ext: string}>,
     *   boxes: array<string, string>, total: ?string, total_words: ?string, notes: ?string, terms_title: string, terms: ?string
     * } $doc  optional: line_head (header of the first column, default PRODUCT), ship_to (false = no "Ship to" box, e.g. a service),
     *          attn (lines "ATTN: Name", "Phone: …", "Email: …" of the recipient; default: the contact), ship_text (the whole "Ship to" block,
     *          line 1 bold) + ship_attn (its ATTN lines), conditions_title + conditions (terms and conditions, after the terms)
     */
    public static function render(array $doc): string
    {
        $c = Settings::company();
        $e = fn (?string $s): string => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
        $nl = fn (?string $s): string => nl2br($e($s));
        $v = $doc['vendor'];

        $logo = $c['logo'] !== '' ? '<img class="logo" src="' . $e($c['logo']) . '" alt="">' : '';
        $ids = '';
        foreach (['gstin' => 'GST', 'udyam' => 'UDYAM', 'iec' => 'IEC'] as $k => $label) {
            if ($c[$k] !== '') {
                $ids .= '<div>' . $label . ': ' . $e($c[$k]) . '</div>';
            }
        }
        $meta = '';
        foreach ($doc['meta'] as $label => $value) {
            $meta .= '<tr><th>' . $e($label) . '</th><td>' . $e($value) . '</td></tr>';
        }

        $vendorAddress = trim(implode("\n", array_filter([
            $v->address, trim(implode(', ', array_filter([$v->city, $v->state, $v->postal_code]))), self::country($v->country),
        ])));
        $attnLines = $doc['attn'] ?? self::contactLines($doc['contact'] ?? null);
        $attn = $e(implode("\n", $attnLines));
        $lineHead = $e($doc['line_head'] ?? 'PRODUCT');

        $boxes = '';
        foreach ($doc['boxes'] as $label => $value) {
            $boxes .= '<td><div class="bh">' . $e($label) . '</div><div class="bv">' . $e($value !== '' ? $value : '–') . '</div></td>';
        }

        // RFQ: no prices (we ask for them), but the manufacturer we want; PO: prices
        $isRfq = ($doc['mode'] ?? 'po') === 'rfq';
        $rows = '';
        foreach ($doc['lines'] as $i => $l) {
            $rows .= '<tr><td class="n">' . ($i + 1) . '</td><td class="p"><b>' . $e($l['product']) . '</b>'
                . ($l['sub'] !== '' ? '<div class="sub">' . $e($l['sub']) . '</div>' : '') . '</td>'
                . ($isRfq ? '<td class="m">' . $e($l['manufacturer'] ?? '') . '</td>' : '')
                . '<td class="q">' . $e($l['qty']) . ' <small>' . $e($l['unit']) . '</small></td>'
                . ($isRfq ? '' : '<td class="r">' . $e($l['price']) . '</td><td class="r">' . $e($l['ext']) . '</td>') . '</tr>';
        }
        $head = $isRfq
            ? '<th>#</th><th>' . $lineHead . '</th><th class="t" style="text-align:left">MANUFACTURER</th><th class="t" style="text-align:center">QTY.</th>'
            : '<th>#</th><th>' . $lineHead . '</th><th class="t" style="text-align:center">QTY.</th><th class="t">UNIT PRICE</th><th class="t">EXT. PRICE</th>';

        $total = $doc['total'] !== null
            ? '<table class="total"><tr><td class="words">' . $e($doc['total_words']) . '</td><th>TOTAL</th><td class="sum">' . $e($doc['total']) . '</td></tr></table>'
            : '';
        $notes = trim((string) $doc['notes']) !== '' ? '<h3>Notes</h3><div class="txt">' . $nl($doc['notes']) . '</div>' : '';
        $terms = '<h3>' . $e($doc['terms_title']) . '</h3><div class="txt">' . (trim((string) $doc['terms']) !== '' ? $nl($doc['terms']) : '-') . '</div>';
        if (trim((string) ($doc['conditions'] ?? '')) !== '') {
            $terms .= '<h3>' . $e($doc['conditions_title'] ?? 'Terms and conditions') . '</h3><div class="txt">' . $nl($doc['conditions']) . '</div>';
        }
        $footer = $c['document_footer'] !== '' ? '<div class="footer">' . $nl($c['document_footer']) . '</div>' : '';
        $title = $e($doc['title']);
        // "Ship to": our delivery address (purchase documents) or the customer's (delivery notes)
        $ship = $doc['ship_to'] ?? null;
        $noShip = $ship === false;
        $ship = $noShip ? null : $ship;
        $shipName = $ship['name'] ?? ($c['delivery_name'] ?: $c['name']);
        $shipAddress = $ship['address'] ?? ($c['delivery_address'] ?: $c['address']);
        $shipGstin = $ship['gstin'] ?? ($c['delivery_gstin'] ?: $c['gstin']);
        $shipAttn = $ship['attn'] ?? '';   // ATTN is entered on each RFQ / PO
        $watermark = ! empty($doc['watermark']) ? '<div class="wm">' . $e($doc['watermark']) . '</div>' : '';
        if (isset($doc['ship_text'])) {
            // an edited block: line 1 bold, then its ATTN lines
            $parts = explode("\n", str_replace("\r", '', (string) $doc['ship_text']), 2);
            $shipBox = '<td><div class="bh">Ship to</div><div class="bv"><b>' . $e($parts[0]) . '</b>' . (isset($parts[1]) ? "\n" . $e($parts[1]) : '')
                . "\n\n" . $e(implode("\n", $doc['ship_attn'] ?? [])) . '</div></td>';
        } else {
            $shipBox = $noShip ? '' : '<td><div class="bh">Ship to</div><div class="bv"><b>' . $e($shipName) . "</b>\n" . $e($shipAddress)
                . "\n\nGSTIN " . $e($shipGstin) . "\n\nATTN: " . $e($shipAttn) . '</div></td>';
        }
        $docName = $e(($doc['meta'][array_key_first($doc['meta'])] ?? '') . ' ' . $v->name);

        return <<<HTML
<!DOCTYPE html>
<html lang="en"><head><meta charset="utf-8"><title>{$docName}</title>
<style>
/* page margin 0: the browser prints no URL / date / title on the PDF; the margins come from the
   repeated header and footer rows of table.page (on every page) */
@page { size: A4; margin: 0; }
table.page { width: 100%; border-collapse: collapse; }
table.page > thead td { height: 12mm; padding: 0; }
table.page > tfoot td { height: 14mm; padding: 0; }
table.page > tbody > tr > td { padding: 0 12mm; vertical-align: top; }
@media screen { table.page > thead td, table.page > tfoot td { height: 0; } table.page > tbody > tr > td { padding: 0; } }
* { box-sizing: border-box; }
body { font: 10pt Arial, Helvetica, sans-serif; color: #000; margin: 0; }
.bar { font: 14px system-ui, sans-serif; padding: 10px 0 16px; display: flex; gap: 12px; align-items: center; }
.bar button { font: inherit; padding: 6px 14px; background: #107f80; color: #fff; border: 0; border-radius: 6px; cursor: pointer; }
@media print { .bar { display: none; } }
@media screen { body { max-width: 210mm; margin: 0 auto; padding: 0 12mm 12mm; background: #fff; } html { background: #e5e5e5; } }
.head { display: flex; justify-content: space-between; align-items: flex-start; }
.logo { max-height: 22mm; max-width: 60mm; }
h1 { font-size: 24pt; margin: 0; letter-spacing: .5px; }
.top { display: grid; grid-template-columns: 1.1fr 1fr 1.1fr; gap: 6mm; margin: 6mm 0 6mm; }
.company b { display: block; }
.top .contact th { text-align: left; padding: 0 8px 4px 0; }
.meta { width: 100%; border-collapse: collapse; }
.meta th { text-align: left; font-weight: normal; padding: 1px 6px 1px 0; }
.meta td { text-align: right; padding: 1px 0; }
table.box { width: 100%; border-collapse: collapse; margin-bottom: 4mm; table-layout: fixed; }
table.box td { border: 1px solid #333; vertical-align: top; padding: 0; }
.bh { background: #ddd; font-weight: bold; padding: 2mm; border-bottom: 1px solid #333; text-transform: uppercase; }
.bv { padding: 2mm; white-space: pre-line; min-height: 8mm; }
table.boxes3 td .bh, table.boxes3 td .bv { text-align: center; }
table.lines { width: 100%; border-collapse: collapse; margin-top: 6mm; }
table.lines th { padding: 2mm; text-align: left; color: #fff; background: #000; }
table.lines th.t { background: #5aa9b0; color: #000; text-align: right; }
table.lines td { border: 1px solid #333; padding: 2mm; vertical-align: top; }
table.lines td.n { width: 8mm; }
table.lines td.m { width: 45mm; }
table.lines td.q { width: 26mm; text-align: center; white-space: nowrap; }
table.lines td.r { width: 26mm; text-align: right; white-space: nowrap; }
table.lines tr { page-break-inside: avoid; }
.sub { font-size: 8.5pt; color: #333; margin-top: 1mm; }
table.total { width: 100%; border-collapse: collapse; }
table.total .words { font-weight: bold; padding: 2mm; }
table.total th { text-align: right; padding: 2mm 4mm; width: 30mm; }
table.total .sum { background: #000; color: #fff; font-weight: bold; padding: 2mm; text-align: right; width: 34mm; white-space: nowrap; }
h3 { margin: 6mm 0 1mm; font-size: 11pt; }
.txt { white-space: normal; }
.footer { margin-top: 8mm; font-size: 8.5pt; color: #333; }
.wm { position: fixed; top: 45%; left: 0; right: 0; text-align: center; transform: rotate(-30deg); font-size: 64pt; font-weight: bold;
      color: rgba(200, 0, 0, .15); pointer-events: none; z-index: 10; }
</style></head>
<body>
<div class="bar"><button type="button" onclick="window.print()">Print / Save as PDF</button><span>Choose "Save as PDF" as printer to get a PDF file (no web address is printed).</span></div>
{$watermark}
<table class="page"><thead><tr><td></td></tr></thead><tfoot><tr><td></td></tr></tfoot><tbody><tr><td>
<div class="head"><div>{$logo}</div><h1>{$title}</h1></div>
<div class="top">
  <div class="company"><b>{$e($c['name'])}</b><div style="margin-top:3mm">{$nl($c['address'])}</div>{$ids}</div>
  <div><table class="contact"><tr><th>Phone</th><td>{$e($c['phone'])}</td></tr><tr><th>Email</th><td>{$e($c['email'])}</td></tr></table></div>
  <div><table class="meta">{$meta}</table></div>
</div>
<table class="box"><tr>
  <td><div class="bh">Recipient</div><div class="bv"><b>{$e($v->name)}</b>
{$e($vendorAddress)}

TAX ID/GSTIN/VAT - {$e($v->tax_id)}

{$attn}</div></td>
  {$shipBox}
</tr></table>
<table class="box boxes3"><tr>{$boxes}</tr></table>
<table class="lines"><thead><tr>{$head}</tr></thead>
<tbody>{$rows}</tbody></table>
{$total}
{$notes}
{$terms}
{$footer}
</td></tr></tbody></table>
</body></html>
HTML;
    }

    /** "ATTN: Name", "Phone: …", "Email: …" of a vendor contact. @return list<string> */
    public static function contactLines(?object $contact): array
    {
        return array_values(array_filter([
            'ATTN: ' . trim((string) ($contact->name ?? '')),
            trim((string) ($contact->phone ?? '')) !== '' ? 'Phone: ' . trim((string) $contact->phone) : '',
            trim((string) ($contact->email ?? '')) !== '' ? 'Email: ' . trim((string) $contact->email) : '',
        ], fn ($l) => $l !== ''));
    }

    public static function country(?string $code): string
    {
        $names = ['IN' => 'India', 'CN' => 'China', 'HK' => 'Hong Kong', 'TW' => 'Taiwan', 'US' => 'USA', 'DE' => 'Germany', 'PL' => 'Poland',
            'GB' => 'United Kingdom', 'SG' => 'Singapore', 'JP' => 'Japan', 'KR' => 'South Korea', 'MY' => 'Malaysia', 'TH' => 'Thailand',
            'VN' => 'Vietnam', 'AE' => 'United Arab Emirates', 'NL' => 'Netherlands', 'FR' => 'France', 'IT' => 'Italy', 'CH' => 'Switzerland',
            'CZ' => 'Czechia', 'IL' => 'Israel', 'CA' => 'Canada', 'AU' => 'Australia'];

        return $code ? ($names[$code] ?? $code) : '';
    }

    /** "USD One Thousand, Two Hundred And Eighty-six And Seventy Cents Only." (Paise for INR) */
    public static function amountInWords(float $amount, string $currency): string
    {
        $whole = (int) floor($amount + 0.0000001);
        $fraction = (int) round(($amount - $whole) * 100);
        $sub = $currency === 'INR' ? 'Paise' : 'Cents';
        $text = $currency . ' ' . self::words($whole);
        if ($fraction > 0) {
            $text .= ' And ' . self::words($fraction) . ' ' . $sub;
        }

        return $text . ' Only.';
    }

    private static function words(int $n): string
    {
        $ones = ['Zero', 'One', 'Two', 'Three', 'Four', 'Five', 'Six', 'Seven', 'Eight', 'Nine', 'Ten', 'Eleven', 'Twelve', 'Thirteen',
            'Fourteen', 'Fifteen', 'Sixteen', 'Seventeen', 'Eighteen', 'Nineteen'];
        $tens = ['', '', 'Twenty', 'Thirty', 'Forty', 'Fifty', 'Sixty', 'Seventy', 'Eighty', 'Ninety'];
        if ($n < 20) {
            return $ones[$n];
        }
        if ($n < 100) {
            return $tens[intdiv($n, 10)] . ($n % 10 ? '-' . strtolower($ones[$n % 10]) : '');
        }
        if ($n < 1000) {
            return $ones[intdiv($n, 100)] . ' Hundred' . ($n % 100 ? ' And ' . self::words($n % 100) : '');
        }
        foreach ([1000000000 => 'Billion', 1000000 => 'Million', 1000 => 'Thousand'] as $value => $name) {
            if ($n >= $value) {
                return self::words(intdiv($n, $value)) . ' ' . $name . ($n % $value ? ', ' . self::words($n % $value) : '');
            }
        }

        return (string) $n;
    }
}
