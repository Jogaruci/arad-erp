<?php

declare(strict_types=1);

namespace Modules\Inventory\Import;

use RuntimeException;

/**
 * Reads the two exports of the old system and merges them into one record per item:
 *   - Products (CSV): part_number, product_name, description, manufacture_id, bom,
 *     uom_short_code, hs_code, safety_stock, moq, package, mounting, packing, RoHS
 *   - Stock Summary (XLSX or CSV): Part#, Name, Category, Closing, Cost Price
 * Rows are matched by part number, otherwise by name.
 */
final class LegacyExport
{
    /** Old units -> units of the new system. */
    public const UNITS = ['PCS' => 'PCS', 'NOS' => 'PCS', 'PAC' => 'PCS', 'BAG' => 'PCS', 'ROL' => 'PCS', 'SET' => 'SET',
        'MTR' => 'M', 'M' => 'M', 'MM' => 'MM', 'KGS' => 'KG', 'KG' => 'KG', 'GMS' => 'KG'];

    private const PACKING = ['reel' => 'Reel', 'bag' => 'Bag', 'tray' => 'Tray', 'box' => 'Box', 'tube' => 'Tube', 'cut tape' => 'Cut Tape'];

    /**
     * @return array{records: list<array<string, mixed>>, location: ?string, stats: array<string, int>}
     */
    public static function load(?string $productsPath, ?string $stockPath): array
    {
        $products = $productsPath ? self::readProducts($productsPath) : [];
        [$stock, $location] = $stockPath ? self::readStock($stockPath) : [[], null];

        // index stock rows
        $stockByPn = [];
        $stockByName = [];
        foreach ($stock as $i => $row) {
            if ($row['part_number'] !== '') {
                $stockByPn[mb_strtolower($row['part_number'])] = $i;
            }
            $stockByName[self::nameKey($row['name'])][] = $i;
        }

        $records = [];
        $usedStock = [];
        foreach ($products as $p) {
            $si = null;
            $byPn = $p['part_number'] !== '' ? ($stockByPn[mb_strtolower($p['part_number'])] ?? null) : null;
            if ($byPn !== null && ! isset($usedStock[$byPn])) {
                $si = $byPn;
            } else {
                foreach ($stockByName[self::nameKey($p['name'])] ?? [] as $candidate) {
                    if (! isset($usedStock[$candidate])) {
                        $si = $candidate;
                        break;
                    }
                }
            }
            if ($si !== null) {
                $usedStock[$si] = true;
            }
            $records[] = self::merge($p, $si !== null ? $stock[$si] : null);
        }

        // stock rows without a product row (or a stock file only)
        foreach ($stock as $i => $row) {
            if (! isset($usedStock[$i])) {
                $records[] = self::merge(null, $row);
            }
        }

        $stats = [
            'products_rows' => count($products),
            'stock_rows' => count($stock),
            'matched' => count($usedStock),
            'records' => count($records),
        ];

        return ['records' => $records, 'location' => $location, 'stats' => $stats];
    }

    /** Key for matching by name: without "(V)" marks, case and extra spaces. */
    public static function nameKey(string $name): string
    {
        return mb_strtolower(NameParser::cleanName($name));
    }

    // ------------------------------------------------------------------

    /** @return list<array<string, mixed>> */
    private static function readProducts(string $path): array
    {
        $rows = self::readCsv($path);
        if ($rows === []) {
            return [];
        }
        $header = array_map(fn ($h) => mb_strtolower(trim((string) $h)), array_shift($rows));
        if (! in_array('product_name', $header, true)) {
            throw new RuntimeException('The products file has no "product_name" column.');
        }

        $out = [];
        foreach ($rows as $row) {
            $r = [];
            foreach ($header as $i => $key) {
                $r[$key] = trim(str_replace("\t", '', (string) ($row[$i] ?? '')));
            }
            if (($r['product_name'] ?? '') === '') {
                continue;
            }
            $out[] = [
                'part_number' => self::clean($r['part_number'] ?? ''),
                'name' => $r['product_name'],
                'description' => self::nullIfEmpty($r['description'] ?? ''),
                'manufacturer' => in_array($r['manufacture_id'] ?? '', ['', '0', 'NULL'], true) ? null : $r['manufacture_id'],
                'bom' => strtoupper($r['bom'] ?? '') === 'Y',
                'uom' => strtoupper($r['uom_short_code'] ?? ''),
                'hs_code' => preg_match('/^\d{4,14}$/', $r['hs_code'] ?? '') ? $r['hs_code'] : null,
                'min_stock' => is_numeric($r['safety_stock'] ?? '') ? (float) $r['safety_stock'] : 0.0,
                'moq' => is_numeric($r['moq'] ?? '') && (float) $r['moq'] > 0 ? (float) $r['moq'] : null,
                'package_raw' => $r['package'] ?? '',
                'mounting_raw' => $r['mounting'] ?? '',
                'packing_raw' => $r['packing'] ?? '',
                'rohs' => (($r['rohs'] ?? '') !== '' || ($r['supplier 1'] ?? '') === 'RoHS'
                    || in_array('RoHS', [$r['package'] ?? '', $r['mounting'] ?? '', $r['packing'] ?? ''], true)) ? 'yes' : 'unknown',
            ];
        }

        return $out;
    }

    /** @return array{0: list<array<string, mixed>>, 1: ?string} */
    private static function readStock(string $path): array
    {
        $rows = str_ends_with(mb_strtolower($path), '.xlsx') ? XlsxReader::rows($path) : self::readCsv($path);

        $location = null;
        $headerIndex = null;
        foreach (array_slice($rows, 0, 10, true) as $i => $row) {
            $cells = array_map(fn ($c) => mb_strtolower(trim((string) $c)), $row);
            if (($cells[0] ?? '') === 'location') {
                $location = trim((string) ($row[1] ?? '')) ?: null;
            }
            if (in_array('name', $cells, true) && (in_array('closing', $cells, true) || in_array('quantity', $cells, true) || in_array('qty', $cells, true))) {
                $headerIndex = $i;
                break;
            }
        }
        if ($headerIndex === null) {
            throw new RuntimeException('The stock file must have a header row with "Name" and "Closing" (or "Quantity").');
        }

        $header = array_map(fn ($c) => mb_strtolower(trim((string) $c)), $rows[$headerIndex]);
        $col = function (array $names) use ($header): ?int {
            foreach ($header as $i => $h) {
                if (in_array($h, $names, true)) {
                    return $i;
                }
            }

            return null;
        };
        $cPn = $col(['part#', 'part_number', 'part number', 'part no', 'part no.']);
        $cName = $col(['name', 'product_name']);
        $cCat = $col(['category']);
        $cQty = $col(['closing', 'quantity', 'qty']);
        $cCost = $col(['cost price', 'cost_price', 'cost']);

        $out = [];
        foreach (array_slice($rows, $headerIndex + 1) as $row) {
            $name = trim((string) ($row[$cName] ?? ''));
            if ($name === '') {
                continue;
            }
            $qty = $row[$cQty] ?? null;
            $cost = $cCost !== null ? ($row[$cCost] ?? null) : null;
            $out[] = [
                'part_number' => $cPn !== null ? self::clean((string) ($row[$cPn] ?? '')) : '',
                'name' => $name,
                'category' => $cCat !== null ? (trim(preg_replace('/\s+/', ' ', (string) ($row[$cCat] ?? ''))) ?: null) : null,
                'quantity' => is_numeric($qty) ? (float) $qty : 0.0,
                'cost' => is_numeric($cost) && (float) $cost > 0 ? (float) $cost : null,
            ];
        }

        return [$out, $location];
    }

    /**
     * @param array<string, mixed>|null $p product row
     * @param array<string, mixed>|null $s stock row
     * @return array<string, mixed>
     */
    private static function merge(?array $p, ?array $s): array
    {
        $rawName = (string) ($p['name'] ?? $s['name']);
        $parsed = NameParser::parse($rawName, $s['category'] ?? null);

        // package / mounting / packing: the export mixes them up ("reel 1000" in mounting, "TH" in package)
        $package = null;
        $mounting = null;
        $packing = null;
        $packQty = null;
        foreach ([$p['package_raw'] ?? '', $p['mounting_raw'] ?? '', $p['packing_raw'] ?? ''] as $value) {
            $value = trim((string) $value);
            if ($value === '' || strcasecmp($value, 'RoHS') === 0) {
                continue;
            }
            if (preg_match('/^(reel|bag|tray|box|tube|cut tape)\s*(\d+)?$/i', $value, $m)) {
                $packing = self::PACKING[mb_strtolower($m[1])];
                $packQty = isset($m[2]) && $m[2] !== '' ? (float) $m[2] : $packQty;
            } elseif (in_array(strtoupper($value), ['SMD', 'TH', 'THT'], true)) {
                $mounting = strtoupper($value) === 'SMD' ? 'SMD' : 'TH';
            } elseif (preg_match('/^\d{1,2}$/', $value)) {
                continue;                               // "0", "1", "2": not a package
            } elseif (preg_match('/^\d{3}$/', $value)) {
                $package = '0' . $value;                // 402 -> 0402
            } elseif (strcasecmp($value, 'wire') !== 0) {
                $package ??= $value;
            }
        }
        $package ??= $parsed['package'];
        $mounting ??= $parsed['mounting'];
        if ($mounting === null && $package !== null && in_array($package, NameParser::CHIP_SIZES, true)) {
            $mounting = 'SMD';
        }

        $quantity = (float) ($s['quantity'] ?? 0);

        return [
            'part_number' => (string) ($p['part_number'] ?? $s['part_number'] ?? ''),
            'raw_name' => $rawName,
            'name' => NameParser::cleanName($rawName),
            'inactive' => (bool) preg_match('/\bDELETE\b/', $rawName),
            'description' => $p['description'] ?? null,
            'manufacturer' => $p['manufacturer'] ?? null,
            'is_assembly' => (bool) ($p['bom'] ?? false),
            'unit' => self::UNITS[(string) ($p['uom'] ?? '')] ?? 'PCS',
            'hs_code' => $p['hs_code'] ?? null,
            'min_stock' => (float) ($p['min_stock'] ?? 0),
            'moq' => $p['moq'] ?? null,
            'package' => $package,
            'mounting' => $mounting,
            'packing' => $packing,
            'pack_quantity' => $packQty,
            'rohs' => $p['rohs'] ?? 'unknown',
            'legacy_category' => $s['category'] ?? null,
            'in_stock_report' => $s !== null,
            'quantity' => $quantity,
            'negative_quantity' => $quantity < 0,
            'cost' => $s['cost'] ?? null,
            'type' => $parsed['type'],
            'attributes' => $parsed['attributes'],
        ];
    }

    /** @return list<list<string>> */
    private static function readCsv(string $path): array
    {
        $handle = fopen($path, 'rb');
        if ($handle === false) {
            throw new RuntimeException('Cannot read the file.');
        }
        $first = (string) fgets($handle);
        rewind($handle);
        $delimiter = substr_count($first, ';') > substr_count($first, ',') ? ';' : ',';

        $rows = [];
        while (($row = fgetcsv($handle, 0, $delimiter, '"', '')) !== false) {
            if ($row === [null]) {
                continue;
            }
            $rows[] = array_map(fn ($v) => self::utf8((string) $v), $row);
        }
        fclose($handle);
        if (isset($rows[0][0])) {
            $rows[0][0] = preg_replace('/^\xEF\xBB\xBF/', '', $rows[0][0]) ?? $rows[0][0];
        }

        return $rows;
    }

    private static function utf8(string $v): string
    {
        return mb_check_encoding($v, 'UTF-8') ? $v : (mb_convert_encoding($v, 'UTF-8', 'Windows-1250') ?: $v);
    }

    private static function clean(string $v): string
    {
        return trim(str_replace("\t", '', $v));
    }

    private static function nullIfEmpty(string $v): ?string
    {
        $v = trim($v);

        return $v === '' ? null : $v;
    }
}
