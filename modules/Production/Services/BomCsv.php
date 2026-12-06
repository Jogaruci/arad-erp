<?php

declare(strict_types=1);

namespace Modules\Production\Services;

use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * BOM files in the format of the old system:
 *   sr.no., name, part_number, manufacturer, category, reference_designator, process,
 *   default_quantity, default_uom, ..., is_optional, has_substitute, is_substitute, substitute_for
 * A substitute is an extra row with the same sr.no., is_substitute = 1 and
 * substitute_for = part number of the main part.
 */
final class BomCsv
{
    public const HEADER = ['sr.no.', 'name', 'part_number', 'manufacturer', 'category', 'reference_designator', 'process', 'default_quantity',
        'default_uom', 'alt', 'alt_qty', 'alt_uom', 'tolerance', 'pre_weighted_batch', 'is_optional', 'has_substitute', 'is_substitute', 'substitute_for'];

    /**
     * @return list<array{sr: string, part_number: string, name: string, manufacturer: string, designators: string, quantity: string,
     *   uom: string, is_optional: bool, substitutes: list<array{part_number: string, name: string, manufacturer: string}>}>
     */
    public static function parse(string $path): array
    {
        $fh = fopen($path, 'r');
        if ($fh === false) {
            throw new RuntimeException('Cannot read the file.');
        }
        $first = (string) fgets($fh);
        $delimiter = substr_count($first, ';') > substr_count($first, ',') ? ';' : ',';
        $header = str_getcsv(preg_replace('/^\xEF\xBB\xBF/', '', trim($first)) ?? '', $delimiter, '"', '');
        $col = array_flip(array_map(fn ($h) => strtolower(trim($h)), $header));
        foreach (['part_number', 'default_quantity'] as $required) {
            if (! isset($col[$required])) {
                fclose($fh);
                throw new RuntimeException("Column \"{$required}\" is missing in the file.");
            }
        }
        $get = fn (array $r, string $k): string => isset($col[$k]) ? trim((string) ($r[$col[$k]] ?? '')) : '';

        $lines = [];
        $byPart = [];
        $pendingSubs = [];
        while (($r = fgetcsv($fh, 0, $delimiter, '"', '')) !== false) {
            if ($r === [null] || $get($r, 'part_number') === '') {
                continue;
            }
            $row = [
                'part_number' => $get($r, 'part_number'),
                'name' => $get($r, 'name'),
                'manufacturer' => $get($r, 'manufacturer'),
            ];
            if ($get($r, 'is_substitute') === '1') {
                $pendingSubs[] = $row + ['for' => $get($r, 'substitute_for'), 'sr' => $get($r, 'sr.no.')];
                continue;
            }
            $qty = str_replace(',', '.', $get($r, 'default_quantity'));
            $lines[] = $row + [
                'sr' => $get($r, 'sr.no.'),
                'designators' => preg_replace('/\s*,\s*/', ', ', $get($r, 'reference_designator')) ?? '',
                'quantity' => is_numeric($qty) && (float) $qty > 0 ? $qty : '1',
                'uom' => strtoupper($get($r, 'default_uom')),
                'is_optional' => $get($r, 'is_optional') === '1',
                'substitutes' => [],
            ];
            $byPart[mb_strtolower($row['part_number'])] = count($lines) - 1;
        }
        fclose($fh);

        foreach ($pendingSubs as $s) {
            $i = $byPart[mb_strtolower($s['for'])] ?? null;
            if ($i === null) { // fall back to the same sr.no.
                foreach ($lines as $k => $l) {
                    if ($l['sr'] !== '' && $l['sr'] === $s['sr']) {
                        $i = $k;
                        break;
                    }
                }
            }
            if ($i !== null) {
                $lines[$i]['substitutes'][] = ['part_number' => $s['part_number'], 'name' => $s['name'], 'manufacturer' => $s['manufacturer']];
            }
        }
        if ($lines === []) {
            throw new RuntimeException('No parts found in the file.');
        }

        return $lines;
    }

    /** Inventory items by part number (case-insensitive; active items first). @param list<string> $partNumbers @return array<string, object> */
    public static function match(array $partNumbers): array
    {
        $keys = array_values(array_unique(array_filter(array_map(fn ($p) => mb_strtolower(trim($p)), $partNumbers))));
        if ($keys === []) {
            return [];
        }
        $rows = DB::table('inv_items as i')->leftJoin('inv_manufacturers as m', 'm.id', '=', 'i.manufacturer_id')
            ->whereNull('i.deleted_at')
            ->whereIn(DB::raw('lower(trim(i.part_number))'), $keys)
            ->orderByRaw("i.status = 'active' DESC")->orderBy('i.code_number')
            ->get(['i.id', 'i.uuid', 'i.code', 'i.name', 'i.part_number', 'i.status', 'i.unit_code', 'm.name as manufacturer',
                DB::raw('lower(trim(i.part_number)) AS k')]);
        $result = [];
        foreach ($rows as $r) {
            $result[$r->k] ??= $r;
        }

        return $result;
    }

    /** CSV of a revision in the same format (substitutes from Inventory), to edit and import again. */
    public static function export(int $revisionId): string
    {
        $lines = DB::table('prd_bom_lines as l')->join('inv_items as i', 'i.id', '=', 'l.item_id')
            ->leftJoin('inv_manufacturers as m', 'm.id', '=', 'i.manufacturer_id')
            ->leftJoin('inv_categories as c', 'c.id', '=', 'i.category_id')
            ->where('l.revision_id', $revisionId)->orderBy('l.sort')->orderBy('l.id')
            ->get(['l.item_id', 'l.designators', 'l.quantity', 'l.is_optional', 'i.name', 'i.part_number', 'i.code', 'i.unit_code',
                'm.name as manufacturer', 'c.name as category']);
        $subs = DB::table('inv_item_substitutes_resolved as s')->join('inv_items as i', 'i.id', '=', 's.substitute_id')
            ->leftJoin('inv_manufacturers as m', 'm.id', '=', 'i.manufacturer_id')
            ->leftJoin('inv_categories as c', 'c.id', '=', 'i.category_id')
            ->whereIn('s.item_id', $lines->pluck('item_id')->all() ?: [0])->whereNull('i.deleted_at')
            ->orderBy('i.code_number')
            ->get(['s.item_id', 'i.name', 'i.part_number', 'i.code', 'i.unit_code', 'm.name as manufacturer', 'c.name as category'])
            ->groupBy('item_id');

        $out = fopen('php://temp', 'r+');
        fputcsv($out, self::HEADER, ',', '"', '');
        foreach ($lines as $n => $l) {
            $sr = $n + 1;
            $qty = WoService::plain($l->quantity);
            $itemSubs = $subs[$l->item_id] ?? collect();
            $pn = $l->part_number ?: $l->code;
            fputcsv($out, [$sr, $l->name, $pn, $l->manufacturer, $l->category, $l->designators, '', $qty, $l->unit_code, 0, '', '', '', 0,
                $l->is_optional ? 1 : 0, $itemSubs->isNotEmpty() ? 1 : 0, 0, ''], ',', '"', '');
            foreach ($itemSubs as $s) {
                fputcsv($out, [$sr, $s->name, $s->part_number ?: $s->code, $s->manufacturer, $s->category, $l->designators, '', $qty, $s->unit_code,
                    0, '', '', '', 0, 0, 0, 1, $pn], ',', '"', '');
            }
        }
        rewind($out);
        $csv = (string) stream_get_contents($out);
        fclose($out);

        return "\xEF\xBB\xBF" . $csv; // BOM: Excel opens UTF-8 correctly
    }
}
