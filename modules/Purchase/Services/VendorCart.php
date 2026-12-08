<?php

declare(strict_types=1);

namespace Modules\Purchase\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Purchase\Support\Num;

/**
 * The vendor's web-shop cart (CSV export) back into the RFQ: what was really ordered and at what price.
 * Works with the LCSC cart export and other carts with similar columns (element14 / Farnell…):
 * quantity, unit price, vendor part number, MPN, customer part number (our code, sent with the BOM upload).
 *
 * Lines are matched: our code (Customer #) -> vendor part number -> MPN = our part number.
 */
final class VendorCart
{
    /** @return array{rows: list<array<string, mixed>>, currency: ?string} */
    public static function read(string $path): array
    {
        $fh = fopen($path, 'rb');
        if ($fh === false) {
            throw ValidationException::withMessages(['file' => 'The file cannot be read.']);
        }
        $first = (string) preg_replace('/^\xEF\xBB\xBF/', '', (string) fgets($fh));
        $delimiter = substr_count($first, ';') > substr_count($first, ',') ? ';' : (substr_count($first, "\t") > substr_count($first, ',') ? "\t" : ',');
        $raw = str_getcsv(trim($first), $delimiter, '"', '');
        $header = array_map(fn ($h) => trim((string) preg_replace('/[^a-z0-9]+/', '_', strtolower((string) $h)), '_'), $raw);
        $col = function (array $names) use ($header): ?int {
            foreach ($names as $n) {
                foreach ($header as $i => $h) {
                    if ($h === $n || str_starts_with($h, $n . '_')) {
                        return $i;
                    }
                }
            }

            return null;
        };
        $c = [
            'qty' => $col(['quantity', 'qty', 'order_qty', 'order_quantity']),
            'price' => $col(['unit_price', 'price_each', 'unit_cost', 'price']),
            'vendor_no' => $col(['lcsc', 'lcsc_part_number', 'order_code', 'element14_part_number', 'farnell_part_number', 'newark_part_number',
                'manufacturer_part_number_element14', 'distributor_part_number', 'sku', 'part_no_supplier']),
            'mpn' => $col(['mpn', 'manufacture_part_number', 'manufacturer_part_number', 'mfr_part_number', 'manufacturer_part_no']),
            'customer' => $col(['customer', 'customer_part_number', 'customer_part_no', 'customer_reference', 'your_part_number', 'line_note']),
            'link' => $col(['product_link', 'link', 'url']),
        ];
        if ($c['qty'] === null || $c['price'] === null || ($c['vendor_no'] === null && $c['mpn'] === null && $c['customer'] === null)) {
            fclose($fh);
            throw ValidationException::withMessages(['file' => 'Columns not found: the cart file needs quantity, unit price and a part number column.']);
        }
        // currency from the price header: "Unit Price($)" / "Unit Price (INR)"
        $priceHead = (string) $raw[$c['price']];
        $currency = match (true) {
            str_contains($priceHead, '$') || stripos($priceHead, 'usd') !== false => 'USD',
            str_contains($priceHead, '₹') || stripos($priceHead, 'inr') !== false => 'INR',
            str_contains($priceHead, '€') || stripos($priceHead, 'eur') !== false => 'EUR',
            str_contains($priceHead, '£') || stripos($priceHead, 'gbp') !== false => 'GBP',
            default => null,
        };

        $rows = [];
        $line = 1;
        while (($cells = fgetcsv($fh, 0, $delimiter, '"', '')) !== false) {
            $line++;
            if (count(array_filter($cells, fn ($v) => trim((string) $v) !== '')) === 0) {
                continue;
            }
            $get = fn (string $k) => $c[$k] === null ? '' : trim((string) ($cells[$c[$k]] ?? ''));
            $num = fn (string $v) => is_numeric($v = str_replace([',', ' ', '$', '₹', '€', '£'], '', $v)) ? (float) $v : null;
            $rows[] = [
                'line' => $line, 'vendor_no' => strtoupper($get('vendor_no')), 'mpn' => $get('mpn'), 'customer' => strtoupper($get('customer')),
                'quantity' => $num($get('qty')), 'price' => $num($get('price')),
                'link' => preg_match('#^https?://#i', $get('link')) ? mb_substr($get('link'), 0, 1000) : null,
            ];
            if (count($rows) > 2000) {
                break;
            }
        }
        fclose($fh);

        return ['rows' => $rows, 'currency' => $currency];
    }

    /**
     * Cart rows matched to the RFQ lines.
     *
     * @return array{lines: list<array<string, mixed>>, extra: list<array<string, mixed>>, currency: ?string}
     */
    public static function match(object $rfq, string $path): array
    {
        $cart = self::read($path);
        $lines = DB::table('pur_rfq_lines as rl')->join('inv_items as i', 'i.id', '=', 'rl.item_id')
            ->where('rl.rfq_id', $rfq->id)->orderBy('rl.sort')->orderBy('rl.id')
            ->get(['rl.id', 'rl.item_id', 'rl.quantity', 'rl.unit_price', 'i.code', 'i.name', 'i.part_number', 'i.unit_code',
                DB::raw("(SELECT max(upper(x.supplier_part_number)) FROM inv_item_suppliers x WHERE x.item_id = i.id AND x.supplier_id = {$rfq->supplier_id}) AS vendor_no")]);

        $used = [];
        $out = [];
        foreach ($lines as $l) {
            $hit = null;
            foreach ($cart['rows'] as $k => $r) {
                if (isset($used[$k])) {
                    continue;
                }
                if (($r['customer'] !== '' && $r['customer'] === strtoupper($l->code))
                    || ($r['vendor_no'] !== '' && $l->vendor_no !== null && $r['vendor_no'] === $l->vendor_no)
                    || ($r['mpn'] !== '' && $l->part_number !== null && mb_strtolower(trim($r['mpn'])) === mb_strtolower(trim($l->part_number)))) {
                    $hit = $k;
                    break;
                }
            }
            if ($hit !== null) {
                $used[$hit] = true;
            }
            $r = $hit !== null ? $cart['rows'][$hit] : null;
            $out[] = [
                'id' => (int) $l->id, 'item_id' => (int) $l->item_id, 'code' => $l->code, 'name' => $l->name, 'part_number' => $l->part_number, 'unit' => $l->unit_code,
                'rfq_quantity' => Num::plain($l->quantity), 'in_cart' => $r !== null,
                'quantity' => $r ? Num::plain($r['quantity']) : null, 'price' => $r && $r['price'] !== null ? rtrim(rtrim(sprintf('%.6F', $r['price']), '0'), '.') : null,
                'vendor_no' => $r['vendor_no'] ?? null, 'link' => $r['link'] ?? null, 'cart_line' => $r['line'] ?? null,
            ];
        }
        $extra = array_values(array_filter($cart['rows'], fn ($r, $k) => ! isset($used[$k]), ARRAY_FILTER_USE_BOTH));

        return ['lines' => $out, 'extra' => $extra, 'currency' => $cart['currency']];
    }

    /**
     * Write it: cart lines get the cart quantity and price and stay ticked, lines not in the cart are unticked
     * (not ordered from this vendor). Vendor part numbers and links are saved on the items.
     *
     * @param list<array<string, mixed>> $lines from match()
     */
    public static function apply(object $rfq, array $lines, string $currency): void
    {
        foreach ($lines as $l) {
            if (! $l['in_cart']) {
                DB::table('pur_rfq_lines')->where('id', $l['id'])->update(['is_selected' => false, 'updated_at' => now()]);
                continue;
            }
            if ($l['quantity'] === null || (float) $l['quantity'] <= 0 || $l['price'] === null) {
                throw ValidationException::withMessages(['file' => "{$l['code']}: no quantity or price in the cart file."]);
            }
            DB::table('pur_rfq_lines')->where('id', $l['id'])->update([
                'quantity' => $l['quantity'], 'unit_price' => $l['price'], 'is_selected' => true, 'updated_at' => now(),
                'note' => DB::raw("CASE WHEN note IS NULL OR note = '' THEN 'Web shop cart' ELSE note END"),
            ]);
            if ($l['vendor_no']) {
                $link = DB::table('inv_item_suppliers')->where('item_id', $l['item_id'])->where('supplier_id', $rfq->supplier_id)
                    ->where(fn ($q) => $q->whereRaw('upper(supplier_part_number) = ?', [$l['vendor_no']])->orWhereNull('supplier_part_number'))
                    ->orderByRaw('supplier_part_number IS NULL')->first(['id']);
                $data = ['supplier_part_number' => $l['vendor_no']] + ($l['link'] ? ['product_url' => $l['link']] : []);
                if ($link) {
                    DB::table('inv_item_suppliers')->where('id', $link->id)->update($data + ['updated_at' => now()]);
                } else {
                    DB::table('inv_item_suppliers')->insert(['item_id' => $l['item_id'], 'supplier_id' => $rfq->supplier_id] + $data);
                }
            }
        }
        DB::table('pur_rfqs')->where('id', $rfq->id)->update(['status' => 'quoted', 'currency_code' => $currency, 'updated_at' => now()]);
    }
}
