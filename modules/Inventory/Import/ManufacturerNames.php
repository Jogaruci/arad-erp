<?php

declare(strict_types=1);

namespace Modules\Inventory\Import;

use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Manufacturer names from the old system (number -> name).
 * Accepts the "manufacturers_*.xls" export (an HTML table), CSV or XLSX with the
 * columns ID and Name. For every number:
 *   - "Manufacturer 76" gets its real name ("3M"),
 *   - when the name already exists, items are moved to it and the placeholder is removed
 *     (also merges duplicates of the old system, e.g. Xnrusemi / XNRUsemi),
 *   - unknown numbers are created, so later imports find them.
 * Running it again changes nothing.
 */
final class ManufacturerNames
{
    /** @return list<array{0:string,1:string}> [legacy id, name] */
    public static function read(string $path, string $originalName): array
    {
        $ext = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
        $head = (string) file_get_contents($path, false, null, 0, 2048);

        if (stripos($head, '<table') !== false || stripos($head, '<html') !== false) {
            $html = (string) file_get_contents($path);
            preg_match_all('#<tr[^>]*>\s*<td[^>]*>(.*?)</td>\s*<td[^>]*>(.*?)</td>#is', $html, $m, PREG_SET_ORDER);
            $rows = array_map(fn ($r) => [$r[1], $r[2]], $m);
        } elseif ($ext === 'xlsx') {
            $rows = array_map(fn ($r) => array_values($r), XlsxReader::rows($path));
        } else {
            $rows = [];
            $fh = fopen($path, 'r');
            while (($r = fgetcsv($fh, 0, str_contains($head, ';') && ! str_contains($head, ',') ? ';' : ',', '"', '')) !== false) {
                $rows[] = $r;
            }
            fclose($fh);
        }

        $result = [];
        foreach ($rows as $r) {
            $id = trim(html_entity_decode(strip_tags((string) ($r[0] ?? '')), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            $name = trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags((string) ($r[1] ?? '')), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
            if (preg_match('/^\d{1,9}$/', $id) && $name !== '') {
                $result[] = [$id, mb_substr($name, 0, 120)];
            }
        }
        if ($result === []) {
            throw new RuntimeException('No rows "ID, Name" found in the file.');
        }

        return $result;
    }

    /** @param list<array{0:string,1:string}> $rows @return array<string,int> */
    public function apply(array $rows): array
    {
        $stats = ['rows' => count($rows), 'renamed' => 0, 'merged' => 0, 'created' => 0, 'unchanged' => 0, 'items_moved' => 0];

        DB::transaction(function () use ($rows, &$stats): void {
            foreach ($rows as [$legacyId, $name]) {
                $current = DB::table('inv_manufacturer_legacy_ids')->where('legacy_id', $legacyId)->value('manufacturer_id');
                $byName = DB::table('inv_manufacturers')->whereRaw('lower(name) = lower(?)', [$name])->value('id');

                if ($current === null && $byName === null) {
                    $id = DB::table('inv_manufacturers')->insertGetId(['name' => $name]);
                    DB::table('inv_manufacturer_legacy_ids')->insert(['legacy_id' => $legacyId, 'manufacturer_id' => $id]);
                    $stats['created']++;
                } elseif ($current === null) {
                    DB::table('inv_manufacturer_legacy_ids')->insert(['legacy_id' => $legacyId, 'manufacturer_id' => $byName]);
                    $stats['unchanged']++;
                } elseif ($byName === null) {
                    DB::table('inv_manufacturers')->where('id', $current)->update(['name' => $name, 'updated_at' => now()]);
                    $stats['renamed']++;
                } elseif ((int) $current === (int) $byName) {
                    $stats['unchanged']++;
                } else {
                    // the name exists already: move everything to it
                    $stats['items_moved'] += DB::table('inv_items')->where('manufacturer_id', $current)->update(['manufacturer_id' => $byName]);
                    DB::table('inv_manufacturer_legacy_ids')->where('manufacturer_id', $current)->update(['manufacturer_id' => $byName]);
                    if (! DB::table('inv_items')->where('manufacturer_id', $current)->exists()) {
                        DB::table('inv_manufacturers')->where('id', $current)->delete();
                    }
                    $stats['merged']++;
                }
            }
        });

        return $stats;
    }
}
