<?php

declare(strict_types=1);

namespace Modules\Purchase\Services;

use App\Core\Support\Settings;
use App\Core\Support\SimpleXlsx;

/**
 * RFQ as files for the vendor:
 *  - xlsx: laid out like the PDF (company, recipient, ship to, lines) with columns the vendor fills in
 *    (unit price, MOQ, lead time, remarks);
 *  - CSV for the BOM / parts-list upload of online distributors (LCSC, element14 / Farnell / Newark).
 *    Their upload tools map the columns after upload; the headers follow their templates.
 */
final class RfqExport
{
    public const CSV_FORMATS = [
        'lcsc' => 'LCSC (BOM upload)',
        'element14' => 'element14 / Farnell / Newark (BOM upload)',
    ];

    /**
     * @param object $rfq pur_rfqs row (+ number, currency_code, notes, created_at, sent_at)
     * @param array<string, string> $meta RFQ#, DATE, CURRENCY, PREPARED BY
     * @param list<object> $lines code, name, part_number, manufacturer, quantity, unit, note, supplier_part_number
     */
    /** @param array{attn: list<string>, ship_text: string, ship_attn: list<string>}|null $parties ATTN / Ship to as printed (DocParties::print) */
    public static function xlsx(object $rfq, object $vendor, ?object $contact, array $meta, array $lines, string $path, ?array $parties = null): void
    {
        $c = Settings::company();
        $x = (new SimpleXlsx('RFQ ' . $rfq->number, [5, 33, 18, 10, 7, 15, 9, 11, 20]))->portrait();

        $r = $x->row([$c['name'], '', '', '', '', 'REQUEST FOR QUOTATION'], ['title', 'title', 'title', 'title', 'title', 'title'], 26);
        $x->merge("A{$r}:E{$r}");
        $x->merge("F{$r}:I{$r}");
        $ids = implode('   ', array_filter([
            $c['gstin'] !== '' ? 'GST: ' . $c['gstin'] : '', $c['udyam'] !== '' ? 'UDYAM: ' . $c['udyam'] : '', $c['iec'] !== '' ? 'IEC: ' . $c['iec'] : '',
        ]));
        $left = [trim($c['address']), $ids, trim(implode('   ', array_filter(['Phone: ' . $c['phone'], 'Email: ' . $c['email']], fn ($v) => ! str_ends_with($v, ': '))))];
        $metaRows = [];
        foreach ($meta as $k => $v) {
            $metaRows[] = [$k, $v];
        }
        $n = max(count($left), count($metaRows));
        for ($i = 0; $i < $n; $i++) {
            $m = $metaRows[$i] ?? ['', ''];
            $r = $x->row([$left[$i] ?? '', '', '', '', '', $m[0], $m[1], '', ''], ['wrap', 'wrap', 'wrap', 'wrap', 'wrap', 'label', 'value', 'value', 'value'],
                $i === 0 && substr_count((string) ($left[0] ?? ''), "\n") > 0 ? 14 * (1 + substr_count($left[0], "\n")) : null);
            $x->merge("A{$r}:E{$r}");
            $x->merge("G{$r}:I{$r}");
        }
        $x->row([]);

        $vendorAddress = trim(implode("\n", array_filter([
            $vendor->address, trim(implode(', ', array_filter([$vendor->city, $vendor->state, $vendor->postal_code]))), DocumentHtml::country($vendor->country),
        ])));
        $attn = implode("\n", $parties['attn'] ?? DocumentHtml::contactLines($contact));
        $recipient = trim($vendor->name . "\n" . $vendorAddress . "\n\nTAX ID/GSTIN/VAT - " . $vendor->tax_id . "\n\n" . $attn);
        $ship = $parties !== null ? trim($parties['ship_text'] . "\n\n" . implode("\n", $parties['ship_attn']))
            : trim(($c['delivery_name'] ?: $c['name']) . "\n" . ($c['delivery_address'] ?: $c['address']) . "\n\nGSTIN " . ($c['delivery_gstin'] ?: $c['gstin'])
                . "\n\nATTN: " . $c['delivery_attn']);
        $r = $x->row(['RECIPIENT', '', '', '', '', 'SHIP TO', '', '', ''], array_fill(0, 9, 'head'), 20);
        $x->merge("A{$r}:E{$r}");
        $x->merge("F{$r}:I{$r}");
        $height = 13 * (1 + max(substr_count($recipient, "\n"), substr_count($ship, "\n")));
        $r = $x->row([$recipient, '', '', '', '', $ship, '', '', ''], array_fill(0, 9, 'cell'), $height);
        $x->merge("A{$r}:E{$r}");
        $x->merge("F{$r}:I{$r}");
        $x->row([]);

        $x->header(['#', 'PRODUCT', 'MANUFACTURER', 'QTY.', 'UNIT', 'YOUR UNIT PRICE (' . $rfq->currency_code . ')', 'MOQ', 'LEAD TIME', 'REMARKS / ALTERNATIVE']);
        foreach ($lines as $i => $l) {
            $sub = implode(' · ', array_filter([$l->part_number ? $l->name : null, $l->supplier_part_number ? 'Your part no. ' . $l->supplier_part_number : null, $l->note]));
            $x->row(
                [$i + 1, trim(($l->part_number ?: $l->name) . ($sub !== '' ? "\n" . $sub : '')), (string) $l->manufacturer, $l->quantity, $l->unit, '', '', '', ''],
                ['cell', 'cell', 'cell', 'num', 'cell', 'input', 'input', 'input', 'input'],
                $sub !== '' ? 26 : null,
            );
        }
        $x->row([]);
        if (trim((string) $rfq->notes) !== '') {
            $x->row(['Notes'], 'label');
            $r = $x->row([trim((string) $rfq->notes)], 'wrap', 13 * (1 + substr_count((string) $rfq->notes, "\n")));
            $x->merge("A{$r}:I{$r}");
        }
        $x->row(['Please quote'], 'label');
        $r = $x->row(["Unit price in {$rfq->currency_code} for the exact manufacturer and part number, MOQ, package quantity, lead time and shipping cost."
            . ' If you offer an alternative part, please mark it clearly. Fill in the yellow cells and send the file back.'], 'wrap', 28);
        $x->merge("A{$r}:I{$r}");
        if ($c['document_footer'] !== '') {
            $x->row([]);
            $r = $x->row([$c['document_footer']], 'muted');
            $x->merge("A{$r}:I{$r}");
        }
        $x->save($path);
    }

    /**
     * CSV for the BOM upload of an online distributor.
     *
     * @param list<object> $lines code, name, part_number, manufacturer, quantity, lcsc, element14
     */
    public static function csv(string $format, array $lines): string
    {
        [$head, $row] = match ($format) {
            // LCSC BOM template
            'lcsc' => [
                ['Quantity', 'Manufacture Part Number', 'Manufacturer(optional)', 'Description(optional)', 'LCSC Part Number(optional)', 'Package(optional)', 'Customer Part Number(optional)'],
                fn ($l) => [$l->quantity, (string) $l->part_number, (string) $l->manufacturer, $l->name, (string) $l->lcsc, (string) $l->package, $l->code],
            ],
            // element14 / Farnell / Newark parts list (BOM) upload
            'element14' => [
                ['Quantity', 'Manufacturer Part Number', 'Manufacturer Name', 'element14 Part Number', 'Description', 'Customer Part Number'],
                fn ($l) => [$l->quantity, (string) $l->part_number, (string) $l->manufacturer, (string) $l->element14, $l->name, $l->code],
            ],
        };
        $fh = fopen('php://temp', 'r+');
        fputcsv($fh, $head, ',', '"', '');
        foreach ($lines as $l) {
            fputcsv($fh, array_map(fn ($v) => self::safe((string) $v), $row($l)), ',', '"', '');
        }
        rewind($fh);

        return "\xEF\xBB\xBF" . stream_get_contents($fh);
    }

    /** no formulas in a CSV opened in Excel */
    private static function safe(string $v): string
    {
        return $v !== '' && in_array($v[0], ['=', '+', '-', '@'], true) && ! is_numeric($v) ? "'" . $v : $v;
    }
}
