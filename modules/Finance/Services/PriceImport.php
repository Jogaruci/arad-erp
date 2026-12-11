<?php

declare(strict_types=1);

namespace Modules\Finance\Services;

use Illuminate\Support\Facades\DB;
use Modules\Inventory\Support\PartMatch;
use RuntimeException;

/**
 * Mass import of component cost prices from a CSV file.
 *
 * Columns are found by their header (order does not matter):
 *   part number: part_num, part_number, part no, mpn
 *   price:       cost_price, price, unit_price, list_price (first one found, in this order)
 *   currency:    currency, currency_code (optional – otherwise the currency chosen in the form)
 *   manufacturer: manufacturer, mfr, make, brand (optional – decides when several items have the same part number)
 *   name:        name (used only when the part number is empty and the name matches exactly one item)
 *
 * Part numbers are not unique: when several items have the part number and the manufacturer does not decide,
 * the row is "choose" and the user picks the item (or skips the line) – $choices: line => item uuid | 'skip'.
 *
 * Imported prices get the status "unverified" (shown grey) until they are approved one by one.
 * By default prices that are already approved, entered by hand or from a purchase are kept.
 */
final class PriceImport
{
    /** @return array{rows: list<array<string, mixed>>, summary: array<string, int>} */
    public function analyse(string $path, string $defaultCurrency, bool $overwrite, array $choices = []): array
    {
        $rows = $this->read($path);
        $currencies = DB::table('currencies')->pluck('code')->map(fn ($c) => strtoupper((string) $c))->all();

        $byPart = PartMatch::candidates(array_map(fn ($r) => $r['part'], $rows));
        $ids = [];
        foreach ($byPart as $list) {
            foreach ($list as $c) {
                $ids[] = (int) $c->id;
            }
        }
        $cost = [];
        foreach (array_chunk(array_values(array_unique($ids)), 500) as $chunk) {
            foreach (DB::table('inv_items')->whereIn('id', $chunk)->get(['id', 'uuid', 'code', 'part_number', 'name', 'cost_price', 'cost_currency', 'cost_status']) as $i) {
                $cost[(int) $i->id] = $i;
            }
        }
        $names = array_values(array_unique(array_filter(array_map(fn ($r) => $r['part'] === '' ? mb_strtolower(trim($r['name'])) : '', $rows))));
        $byName = [];
        foreach (array_chunk($names, 500) as $chunk) {
            foreach (DB::table('inv_items')->whereNull('deleted_at')->whereIn(DB::raw('lower(trim(name))'), $chunk)
                ->get(['id', 'uuid', 'code', 'part_number', 'name', 'cost_price', 'cost_currency', 'cost_status']) as $i) {
                $byName[mb_strtolower(trim((string) $i->name))][] = $i;
            }
        }

        $out = [];
        $seen = [];
        $summary = ['total' => 0, 'update' => 0, 'same' => 0, 'keep' => 0, 'not_found' => 0, 'no_price' => 0, 'choose' => 0, 'skipped' => 0, 'ambiguous' => 0, 'duplicate' => 0, 'empty' => 0];
        foreach ($rows as $r) {
            if ($r['part'] === '' && $r['name'] === '') {
                $summary['empty']++;

                continue;
            }
            $summary['total']++;
            $currency = $r['currency'] !== '' ? strtoupper($r['currency']) : $defaultCurrency;
            $row = ['line' => $r['line'], 'part_number' => $r['part'], 'name' => $r['name'], 'manufacturer' => $r['maker'], 'price' => $r['price'], 'currency' => $currency,
                'item' => null, 'old_price' => null, 'old_currency' => null, 'old_status' => null, 'action' => '', 'message' => '', 'candidates' => []];

            $pick = null;      // matched item (with cost fields)
            $choose = '';      // reason when the user has to choose
            if ($r['part'] !== '') {
                $how = 'part number';
                $cands = $byPart[mb_strtolower(trim($r['part']))] ?? [];
                $found = $cands;
                $chosen = $choices[(string) $r['line']] ?? $choices[$r['line']] ?? null;
                if ($chosen === 'skip' && $cands !== []) {
                    $found = [];
                    $choose = 'skip';
                } elseif ($chosen !== null && ($hit = array_values(array_filter($cands, fn ($c) => $c->uuid === $chosen))) !== []) {
                    $pick = $cost[(int) $hit[0]->id] ?? null;
                } elseif ($cands !== []) {
                    $res = PartMatch::resolve($cands, $r['maker']);
                    if ($res['item'] !== null) {
                        $pick = $cost[(int) $res['item']->id] ?? null;
                    } else {
                        $choose = $res['why'];
                    }
                }
                if ($pick === null && $choose === '' && $cands !== []) {
                    $choose = 'item not found';
                }
                $found = $pick !== null ? [$pick] : ($choose !== '' ? [] : $found);
                if ($cands !== [] && (count($cands) > 1 || $chosen !== null || $choose !== '')) {
                    $row['candidates'] = array_map(fn ($c) => array_diff_key(PartMatch::brief($c), ['id' => 0]), $cands);
                }
            } else {
                $found = $byName[mb_strtolower(trim($r['name']))] ?? [];
                $how = 'name (no part number)';
            }

            if ($r['price'] === null) {
                $row['action'] = 'no_price';
                $row['message'] = $r['raw_price'] === '' ? 'no price' : "not a price: \"{$r['raw_price']}\"";
            } elseif ((float) $r['price'] <= 0) {
                $row['action'] = 'no_price';
                $row['message'] = 'price is 0';
            } elseif (! in_array($currency, $currencies, true)) {
                $row['action'] = 'no_price';
                $row['message'] = "unknown currency {$currency}";
            } elseif ($choose === 'skip') {
                $row['action'] = 'skipped';
                $row['message'] = 'skipped (your choice)';
            } elseif ($choose !== '') {
                $row['action'] = 'choose';
                $row['message'] = $choose;
            } elseif ($found === []) {
                $row['action'] = 'not_found';
                $row['message'] = "no item with this {$how}";
            } elseif (count($found) > 1) {
                $row['action'] = 'ambiguous';
                $row['message'] = count($found) . " items with this {$how}";
            }

            if (count($found) === 1 && $choose === '') {
                $i = $found[0];
                $row['item'] = ['uuid' => $i->uuid, 'code' => $i->code, 'part_number' => $i->part_number, 'name' => $i->name, 'id' => (int) $i->id];
                $row['old_price'] = $i->cost_price !== null ? (float) $i->cost_price : null;
                $row['old_currency'] = $i->cost_currency;
                $row['old_status'] = $i->cost_status;
                if ($row['action'] === '') {
                    if (isset($seen[$i->id])) {
                        $row['action'] = 'duplicate';
                        $row['message'] = "same item already on line {$seen[$i->id]} – the first one is used";
                    } elseif ($i->cost_price !== null && abs((float) $i->cost_price - (float) $r['price']) < 0.00005 && ($i->cost_currency ?: 'INR') === $currency) {
                        $row['action'] = 'same';
                        $row['message'] = 'same price already';
                    } elseif ($i->cost_price !== null && $i->cost_status !== 'unverified' && ! $overwrite) {
                        $row['action'] = 'keep';
                        $row['message'] = match ($i->cost_status) {
                            'approved' => 'price already approved', 'purchase' => 'price from a purchase', default => 'price entered by hand',
                        } . ' – kept';
                    } else {
                        $row['action'] = 'update';
                        $row['message'] = $i->cost_price === null ? 'new price' : 'price changes';
                    }
                    $seen[$i->id] ??= $r['line'];
                }
            }
            $summary[$row['action']]++;
            $out[] = $row;
        }

        return ['rows' => $out, 'summary' => $summary];
    }

    /** @param list<array<string, mixed>> $rows from analyse() */
    public function apply(array $rows, string $fileName): int
    {
        $note = 'import ' . mb_substr($fileName, 0, 80);
        $n = 0;
        DB::transaction(function () use ($rows, $note, &$n): void {
            foreach ($rows as $r) {
                if ($r['action'] !== 'update') {
                    continue;
                }
                $n += DB::table('inv_items')->where('id', $r['item']['id'])->update([
                    'cost_price' => sprintf('%.6F', (float) $r['price']),
                    'cost_currency' => $r['currency'],
                    'cost_status' => 'unverified',
                    'cost_updated_at' => now(),
                    'cost_approved_at' => null,
                    'cost_approved_by' => null,
                    'cost_note' => $note,
                ]);
            }
        });

        return $n;
    }

    /** @return list<array{line: int, part: string, name: string, maker: string, price: ?float, raw_price: string, currency: string}> */
    private function read(string $path): array
    {
        $fh = fopen($path, 'rb');
        if ($fh === false) {
            throw new RuntimeException('The file cannot be read.');
        }
        $first = fgets($fh) ?: '';
        $first = preg_replace('/^\xEF\xBB\xBF/', '', $first);
        $delimiter = substr_count($first, ';') > substr_count($first, ',') ? ';' : (substr_count($first, "\t") > substr_count($first, ',') ? "\t" : ',');
        $header = array_map(fn ($h) => strtolower(trim(str_replace(['-', ' '], '_', (string) $h))), str_getcsv(trim($first), $delimiter, '"', ''));

        $find = function (array $names) use ($header): ?int {
            foreach ($names as $n) {
                $i = array_search($n, $header, true);
                if ($i !== false) {
                    return (int) $i;
                }
            }

            return null;
        };
        $cPart = $find(['part_num', 'part_number', 'part_no', 'partnumber', 'mpn', 'part']);
        $cPrice = $find(['cost_price', 'price', 'unit_price', 'cost', 'list_price']);
        $cCur = $find(['currency', 'currency_code', 'cur']);
        $cName = $find(['name', 'description']);
        $cMaker = $find(['manufacturer', 'manufacturer_name', 'mfr', 'mfg', 'make', 'brand']);
        if ($cPart === null || $cPrice === null) {
            fclose($fh);
            throw new RuntimeException('The file needs a header with a part number column (part_num / part_number) and a price column (cost_price / price).');
        }

        $out = [];
        $line = 1;
        while (($cells = fgetcsv($fh, 0, $delimiter, '"', '')) !== false) {
            $line++;
            if ($cells === [null] || count(array_filter($cells, fn ($c) => trim((string) $c) !== '')) === 0) {
                continue;
            }
            $raw = trim((string) ($cells[$cPrice] ?? ''));
            $clean = str_replace([' ', "\u{00A0}", '₹', '$', '€'], '', $raw);
            if (preg_match('/^\d{1,3}(,\d{3})+(\.\d+)?$/', $clean)) {
                $clean = str_replace(',', '', $clean);   // 1,234.50
            } elseif (preg_match('/^\d+,\d+$/', $clean)) {
                $clean = str_replace(',', '.', $clean);  // 12,50
            }
            $price = is_numeric($clean) && is_finite((float) $clean) ? (float) $clean : null;
            $out[] = [
                'line' => $line,
                'part' => trim((string) ($cells[$cPart] ?? '')),
                'name' => $cName !== null ? trim((string) ($cells[$cName] ?? '')) : '',
                'maker' => $cMaker !== null ? trim((string) ($cells[$cMaker] ?? '')) : '',
                'price' => $price,
                'raw_price' => $raw,
                'currency' => $cCur !== null ? trim((string) ($cells[$cCur] ?? '')) : '',
            ];
            if (count($out) > 20000) {
                break;
            }
        }
        fclose($fh);

        return $out;
    }
}
