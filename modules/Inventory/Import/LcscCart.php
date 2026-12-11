<?php

declare(strict_types=1);

namespace Modules\Inventory\Import;

use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Import of an LCSC cart export (CSV: Index, LCSC#, MPN, Manufacturer, Package, Customer #, Description,
 * RoHS, Quantity, MOQ, Multiple, Unit Price($), Extended Price($), Product Link).
 *
 * Rules (07/12/2026):
 *  - only rows whose MPN is exactly our part number (case and spaces at the ends ignored) are imported;
 *  - LCSC# and the product link go to the item's suppliers (supplier LCSC);
 *  - manufacturer and package are filled in only when the item has none (never overwritten);
 *  - RoHS is written;
 *  - unit price -> item cost price in USD, status "not approved" with the note "import from LCSC <date>";
 *    also kept in the LCSC price history of the item;
 *  - Index, Customer #, Description, Quantity, MOQ, Multiple and Extended price are not used.
 */
final class LcscCart
{
    /** short names used by LCSC -> full names (used when the full name is already in our list) */
    private const MAKER_ALIASES = [
        'ti' => 'Texas Instruments', 'st' => 'STMicroelectronics', 'adi' => 'Analog Devices', 'nxp' => 'NXP Semiconductors',
        'on' => 'onsemi', 'on semiconductor' => 'onsemi', 'microchip' => 'Microchip Technology', 'infineon' => 'Infineon Technologies',
        'murata' => 'Murata Electronics', 'samsung' => 'Samsung Electro-Mechanics', 'yageo' => 'YAGEO', 'uni-royal' => 'UNI-ROYAL(Uniroyal Elec)',
        'diodes' => 'Diodes Incorporated', 'renesas' => 'Renesas Electronics', 'maxim' => 'Maxim Integrated', 'rohm' => 'ROHM Semiconductor',
        'vishay' => 'Vishay Intertech', 'tdk' => 'TDK', 'espressif' => 'Espressif Systems', 'gigadevice' => 'GigaDevice Semiconductor',
    ];

    /** full name for a known short name ("ti" → "Texas Instruments"), else null */
    public static function fullMakerName(string $name): ?string
    {
        return self::MAKER_ALIASES[mb_strtolower(trim($name))] ?? null;
    }

    /** our manufacturer name for an LCSC one: same name, or the full name of a known short name; else the LCSC name (new in the list) */
    public static function makerName(string $name): array
    {
        $own = DB::table('inv_manufacturers')->whereRaw('lower(name) = lower(?)', [$name])->value('name');
        if ($own !== null) {
            return [(string) $own, true];
        }
        $full = self::MAKER_ALIASES[mb_strtolower(trim($name))] ?? null;
        if ($full !== null && ($own = DB::table('inv_manufacturers')->whereRaw('lower(name) = lower(?)', [$full])->value('name')) !== null) {
            return [(string) $own, true];
        }

        return [$name, false];
    }

    /** @return list<array<string, mixed>> */
    public function read(string $path): array
    {
        $fh = fopen($path, 'rb');
        if ($fh === false) {
            throw new RuntimeException('The file cannot be read.');
        }
        $first = (string) preg_replace('/^\xEF\xBB\xBF/', '', (string) fgets($fh));
        $delimiter = substr_count($first, ';') > substr_count($first, ',') ? ';' : ',';
        $header = array_map(fn ($h) => trim((string) preg_replace('/[^a-z0-9]+/', '_', strtolower((string) $h)), '_'), str_getcsv(trim($first), $delimiter, '"', ''));
        $col = fn (string ...$names) => ($i = array_values(array_intersect($names, $header))[0] ?? null) === null ? null : array_search($i, $header, true);
        $c = [
            'lcsc' => $col('lcsc', 'lcsc_part', 'lcsc_part_number'),
            'mpn' => $col('mpn', 'manufacture_part_number', 'manufacturer_part_number'),
            'manufacturer' => $col('manufacturer'),
            'package' => $col('package'),
            'rohs' => $col('rohs'),
            'price' => $col('unit_price', 'unit_price_usd', 'price'),
            'link' => $col('product_link', 'link', 'url'),
        ];
        if ($c['mpn'] === null || $c['lcsc'] === null) {
            fclose($fh);
            throw new RuntimeException('This does not look like an LCSC cart export: columns "LCSC#" and "MPN" are needed.');
        }

        $rows = [];
        $line = 1;
        while (($cells = fgetcsv($fh, 0, $delimiter, '"', '')) !== false) {
            $line++;
            if (count(array_filter($cells, fn ($v) => trim((string) $v) !== '')) === 0) {
                continue;
            }
            $get = fn (string $k) => $c[$k] === null ? '' : trim((string) ($cells[$c[$k]] ?? ''));
            $rawPrice = str_replace(['$', ' ', ','], '', $get('price'));
            $rows[] = [
                'line' => $line,
                'lcsc' => strtoupper($get('lcsc')),
                'mpn' => $get('mpn'),
                'manufacturer' => $get('manufacturer'),
                'package' => $get('package'),
                'rohs' => match (strtolower($get('rohs'))) { 'yes', 'y', 'true', '1', 'rohs' => 'yes', 'no', 'n', 'false', '0' => 'no', default => null },
                'price' => is_numeric($rawPrice) && (float) $rawPrice > 0 ? (float) $rawPrice : null,
                'link' => preg_match('#^https?://#i', $get('link')) ? mb_substr($get('link'), 0, 1000) : null,
            ];
            if (count($rows) > 5000) {
                break;
            }
        }
        fclose($fh);

        return $rows;
    }

    /**
     * What would change, row by row.
     *
     * @return array{rows: list<array<string, mixed>>, summary: array<string, int>}
     */
    /**
     * @param  array<int|string, string>  $choices  line => item uuid | 'skip' (lines where the user chose the item)
     */
    public function analyse(string $path, int $supplierId, bool $withPrice, bool $approve = false, array $choices = []): array
    {
        $rows = $this->read($path);
        $cols = ['i.id', 'i.uuid', 'i.code', 'i.name', 'i.part_number', 'i.manufacturer_id', 'i.package_id', 'm.name as manufacturer', 'p.name as package',
            'i.rohs', 'i.cost_price', 'i.cost_currency', 'i.cost_status', 'c.name as category', 'i.status'];
        $base = fn () => DB::table('inv_items as i')->leftJoin('inv_manufacturers as m', 'm.id', '=', 'i.manufacturer_id')
            ->leftJoin('inv_packages as p', 'p.id', '=', 'i.package_id')->leftJoin('inv_categories as c', 'c.id', '=', 'i.category_id')->whereNull('i.deleted_at');
        // 1) by our LCSC catalogue numbers, 2) by part number (not unique: the manufacturer decides)
        $items = [];
        $byLcsc = [];
        $parts = array_values(array_unique(array_filter(array_map(fn ($r) => mb_strtolower(trim($r['mpn'])), $rows))));
        foreach (array_chunk($parts, 500) as $chunk) {
            $base()->whereIn(DB::raw('lower(trim(i.part_number))'), $chunk)->orderBy('i.code_number')->get($cols)
                ->each(function ($i) use (&$items): void {
                    $items[mb_strtolower(trim((string) $i->part_number))][] = $i;
                });
        }
        $lcscs = array_values(array_unique(array_filter(array_map(fn ($r) => $r['lcsc'], $rows))));
        if ($supplierId > 0) {
            foreach (array_chunk($lcscs, 500) as $chunk) {
                $base()->join('inv_item_suppliers as s', 's.item_id', '=', 'i.id')->where('s.supplier_id', $supplierId)
                    ->whereIn(DB::raw('upper(s.supplier_part_number)'), $chunk)->orderBy('i.code_number')->get([...$cols, DB::raw('upper(s.supplier_part_number) AS lcsc')])
                    ->each(function ($i) use (&$byLcsc): void {
                        $byLcsc[$i->lcsc][$i->id] = $i;
                    });
            }
        }

        $summary = ['total' => 0, 'import' => 0, 'not_found' => 0, 'choose' => 0, 'duplicate' => 0, 'no_part' => 0, 'skipped' => 0];
        $seen = [];
        $out = [];
        foreach ($rows as $r) {
            $summary['total']++;
            $row = $r + ['item' => null, 'action' => '', 'message' => '', 'changes' => [], 'candidates' => []];
            $found = $r['mpn'] === '' ? [] : ($items[mb_strtolower(trim($r['mpn']))] ?? []);
            $viaLcsc = array_values($byLcsc[$r['lcsc']] ?? []);
            $pick = null;
            $why = '';
            if ($viaLcsc !== []) {
                // the LCSC number is ours already: that item, when the manufacturer agrees
                $ok = array_values(array_filter($viaLcsc, fn ($i) => $r['manufacturer'] === '' || $i->manufacturer === null
                    || \Modules\Inventory\Support\PartMatch::sameMaker($i->manufacturer, $r['manufacturer'])));
                if (count($ok) === 1) {
                    $pick = $ok[0];
                    $why = 'LCSC number';
                }
            }
            if ($pick === null && $found !== []) {
                $res = \Modules\Inventory\Support\PartMatch::resolve($found, $r['manufacturer']);
                $pick = $res['item'];
                $why = $res['why'];
            }
            $cands = [];
            foreach ([...$viaLcsc, ...$found] as $c) {
                $cands[$c->id] = $c;
            }
            $choice = $choices[$r['line']] ?? $choices[(string) $r['line']] ?? null;
            if ($pick === null && $choice !== null && $cands !== []) {
                $row['candidates'] = array_values(array_map(fn ($c) => \Modules\Inventory\Support\PartMatch::brief($c), $cands));
                if ($choice === 'skip') {
                    $row['action'] = 'skipped';
                    $row['message'] = 'skipped by you';
                    $summary['skipped']++;
                    $out[] = $row;

                    continue;
                }
                foreach ($cands as $c) {
                    if ($c->uuid === $choice) {
                        $pick = $c;
                        $why = 'chosen by you';
                    }
                }
            }
            if ($r['mpn'] === '' && $pick === null) {
                $row['action'] = 'no_part';
                $row['message'] = 'no MPN';
            } elseif ($pick === null && $cands === []) {
                $row['action'] = 'not_found';
                $row['message'] = 'no item with this part number';
            } elseif ($pick === null) {
                $row['action'] = 'choose';
                $row['message'] = $why ?: 'the LCSC number belongs to an item of another manufacturer';
                $row['candidates'] = array_values(array_map(fn ($c) => \Modules\Inventory\Support\PartMatch::brief($c), $cands));
            } elseif (isset($seen[$pick->id])) {
                $row['action'] = 'duplicate';
                $row['message'] = "same item already on line {$seen[$pick->id]}";
            } else {
                $i = $pick;
                $row['message'] = $why === 'part number' ? '' : $why;
                $seen[$i->id] = $r['line'];
                $row['action'] = 'import';
                $row['item'] = ['id' => (int) $i->id, 'uuid' => $i->uuid, 'code' => $i->code, 'name' => $i->name, 'part_number' => $i->part_number];
                $row['changes'] = $this->changes($i, $r, $supplierId, $withPrice, $approve);
                if ($row['changes'] === []) {
                    $row['message'] = trim('nothing new ' . ($row['message'] !== '' ? "({$row['message']})" : ''));
                }
            }
            $summary[$row['action']]++;
            $out[] = $row;
        }

        return ['rows' => $out, 'summary' => $summary];
    }

    /** @return list<array{field: string, from: ?string, to: string, kind: string}> */
    private function changes(object $i, array $r, int $supplierId, bool $withPrice, bool $approve): array
    {
        $ch = [];
        if ($r['manufacturer'] !== '') {
            if ($i->manufacturer_id === null) {
                [$name, $exists] = self::makerName($r['manufacturer']);
                $ch[] = ['field' => 'manufacturer', 'from' => null, 'to' => $name, 'kind' => $exists ? 'set' : 'set_new'];
            } elseif (mb_strtolower((string) $i->manufacturer) !== mb_strtolower(self::makerName($r['manufacturer'])[0])) {
                $ch[] = ['field' => 'manufacturer', 'from' => $i->manufacturer, 'to' => $r['manufacturer'], 'kind' => 'keep'];
            }
        }
        if ($r['package'] !== '') {
            if ($i->package_id === null) {
                $exists = DB::table('inv_packages')->whereRaw('lower(name) = lower(?)', [$r['package']])->exists();
                $ch[] = ['field' => 'package', 'from' => null, 'to' => $r['package'], 'kind' => $exists ? 'set' : 'set_new'];
            } elseif (mb_strtolower((string) $i->package) !== mb_strtolower($r['package'])) {
                $ch[] = ['field' => 'package', 'from' => $i->package, 'to' => $r['package'], 'kind' => 'keep'];
            }
        }
        if ($r['rohs'] !== null && $r['rohs'] !== $i->rohs) {
            $ch[] = ['field' => 'rohs', 'from' => $i->rohs, 'to' => $r['rohs'], 'kind' => 'set'];
        }
        if ($withPrice && $r['price'] !== null
            && ! ($i->cost_price !== null && ($i->cost_currency ?: 'INR') === 'USD' && abs((float) $i->cost_price - $r['price']) < 0.0000005
                && (! $approve || $i->cost_status === 'approved'))) {
            $ch[] = ['field' => 'price', 'from' => $i->cost_price !== null ? rtrim(rtrim((string) $i->cost_price, '0'), '.') . ' ' . ($i->cost_currency ?: 'INR') : null,
                'to' => rtrim(rtrim(sprintf('%.6F', $r['price']), '0'), '.') . ' USD', 'kind' => 'set'];
        }
        if ($r['lcsc'] !== '') {
            $link = DB::table('inv_item_suppliers')->where('item_id', $i->id)->where('supplier_id', $supplierId)
                ->where(fn ($q) => $q->whereRaw('upper(supplier_part_number) = ?', [$r['lcsc']])->orWhereNull('supplier_part_number'))
                ->orderByRaw('supplier_part_number IS NULL')->first(['supplier_part_number', 'product_url']);
            if ($link === null) {
                $ch[] = ['field' => 'lcsc', 'from' => null, 'to' => $r['lcsc'] . ($r['link'] ? ' + link' : ''), 'kind' => 'set'];
            } elseif ($link->supplier_part_number === null || ($r['link'] && $link->product_url !== $r['link'])) {
                $ch[] = ['field' => 'lcsc', 'from' => $link->supplier_part_number, 'to' => $r['lcsc'] . ($r['link'] ? ' + link' : ''), 'kind' => 'set'];
            }
        }

        return $ch;
    }

    /**
     * Write the rows marked "import" (run inside a transaction).
     *
     * @param list<array<string, mixed>> $rows from analyse()
     * @return array<string, int>
     */
    public function apply(array $rows, int $supplierId, bool $withPrice, string $fileName, int $userId, bool $approve = false): array
    {
        $today = now()->format('d/m/Y');
        $note = "import from LCSC {$today}";
        $n = ['items' => 0, 'prices' => 0, 'links' => 0, 'manufacturers' => 0, 'packages' => 0, 'new_dictionary' => 0];
        $dict = function (string $table, string $name) use (&$n): int {
            $id = DB::table($table)->whereRaw('lower(name) = lower(?)', [$name])->value('id');
            if ($id === null) {
                $id = DB::table($table)->insertGetId(['name' => mb_substr($name, 0, 200)]);
                $n['new_dictionary']++;
            }

            return (int) $id;
        };

        foreach ($rows as $row) {
            if ($row['action'] !== 'import' || $row['changes'] === []) {
                continue;
            }
            $itemId = (int) $row['item']['id'];
            $update = [];
            foreach ($row['changes'] as $c) {
                if ($c['kind'] === 'keep') {
                    continue;
                }
                switch ($c['field']) {
                    case 'manufacturer':
                        $update['manufacturer_id'] = $dict('inv_manufacturers', self::makerName($row['manufacturer'])[0]);
                        $n['manufacturers']++;
                        break;
                    case 'package':
                        $update['package_id'] = $dict('inv_packages', $row['package']);
                        $n['packages']++;
                        break;
                    case 'rohs':
                        $update['rohs'] = $row['rohs'];
                        break;
                    case 'price':
                        if ($withPrice) {
                            // approved = verified distributor price (black); otherwise waits for approval in Finance (grey)
                            $update += [
                                'cost_price' => sprintf('%.6F', $row['price']), 'cost_currency' => 'USD', 'cost_status' => $approve ? 'approved' : 'unverified',
                                'cost_updated_at' => now(), 'cost_approved_at' => $approve ? now() : null, 'cost_approved_by' => $approve ? $userId : null,
                                'cost_note' => $note,
                            ];
                            $n['prices']++;
                        }
                        break;
                }
            }
            if ($update !== []) {
                // only fill in empty manufacturer / package (also if someone filled them in meanwhile)
                $current = DB::table('inv_items')->where('id', $itemId)->lockForUpdate()->first(['manufacturer_id', 'package_id']);
                if ($current->manufacturer_id !== null) {
                    unset($update['manufacturer_id']);
                }
                if ($current->package_id !== null) {
                    unset($update['package_id']);
                }
                DB::table('inv_items')->where('id', $itemId)->update($update + ['updated_by' => $userId, 'updated_at' => now()]);
            }
            $n['links'] += $this->supplierLink($itemId, $supplierId, $row, $withPrice, $fileName, $userId);
            $n['items']++;
        }

        return $n;
    }

    /** LCSC catalogue number + link (+ the price in the LCSC price history). */
    private function supplierLink(int $itemId, int $supplierId, array $row, bool $withPrice, string $fileName, int $userId): int
    {
        if ($row['lcsc'] === '') {
            return 0;
        }
        $link = DB::table('inv_item_suppliers')->where('item_id', $itemId)->where('supplier_id', $supplierId)
            ->where(fn ($q) => $q->whereRaw('upper(supplier_part_number) = ?', [$row['lcsc']])->orWhereNull('supplier_part_number'))
            ->orderByRaw('supplier_part_number IS NULL')->first(['id']);
        $data = ['supplier_part_number' => $row['lcsc']] + ($row['link'] ? ['product_url' => $row['link']] : []);
        if ($link === null) {
            $linkId = DB::table('inv_item_suppliers')->insertGetId(['item_id' => $itemId, 'supplier_id' => $supplierId] + $data);
        } else {
            $linkId = (int) $link->id;
            DB::table('inv_item_suppliers')->where('id', $linkId)->update($data + ['updated_at' => now()]);
        }
        if ($withPrice && $row['price'] !== null) {
            DB::table('inv_supplier_prices')->insert([
                'item_supplier_id' => $linkId, 'price' => sprintf('%.6F', $row['price']), 'currency_code' => 'USD',
                'price_date' => now()->toDateString(), 'source' => 'import', 'source_ref' => mb_substr('LCSC cart ' . $fileName, 0, 200), 'created_by' => $userId,
            ]);
        }

        return 1;
    }

    /** The supplier "LCSC"; created when missing and $create (0 = not there yet). */
    public static function supplierId(bool $create): int
    {
        $id = DB::table('inv_suppliers')->whereNull('deleted_at')->whereRaw("lower(name) LIKE 'lcsc%'")->orderBy('id')->value('id');
        if ($id !== null || ! $create) {
            return (int) $id;
        }
        $usd = DB::table('currencies')->where('code', 'USD')->exists();

        return (int) DB::table('inv_suppliers')->insertGetId([
            'name' => 'LCSC', 'website' => 'https://www.lcsc.com', 'country' => 'CN', 'currency_code' => $usd ? 'USD' : null,
        ]);
    }
}
