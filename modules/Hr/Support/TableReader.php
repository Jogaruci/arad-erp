<?php

declare(strict_types=1);

namespace Modules\Hr\Support;

use Illuminate\Validation\ValidationException;
use SimpleXMLElement;
use ZipArchive;

/** Reads the first sheet of an .xlsx file or a .csv file into header + rows (strings). */
final class TableReader
{
    /** @return array{header: list<string>, rows: list<list<string>>} */
    public static function read(string $path, string $ext): array
    {
        $rows = strtolower($ext) === 'xlsx' ? self::xlsx($path) : self::csv($path);
        // first non-empty row = header
        while ($rows !== [] && count(array_filter($rows[0], fn ($v) => trim($v) !== '')) === 0) {
            array_shift($rows);
        }
        if ($rows === []) {
            throw ValidationException::withMessages(['file' => 'The file is empty.']);
        }
        $header = array_map(fn ($h) => trim((string) $h), array_shift($rows));
        $rows = array_values(array_filter($rows, fn ($r) => count(array_filter($r, fn ($v) => trim((string) $v) !== '')) > 0));
        $n = count($header);
        $rows = array_map(fn ($r) => array_map(fn ($v) => trim((string) $v), array_pad(array_slice($r, 0, $n), $n, '')), $rows);

        return ['header' => $header, 'rows' => array_slice($rows, 0, 5000)];
    }

    /** @return list<list<string>> */
    private static function csv(string $path): array
    {
        $fh = fopen($path, 'rb');
        if ($fh === false) {
            throw ValidationException::withMessages(['file' => 'The file cannot be read.']);
        }
        $first = (string) preg_replace('/^\xEF\xBB\xBF/', '', (string) fgets($fh));
        $delimiter = substr_count($first, ';') > substr_count($first, ',') ? ';' : (substr_count($first, "\t") > substr_count($first, ',') ? "\t" : ',');
        $out = [str_getcsv(rtrim($first, "\r\n"), $delimiter, '"', '')];
        while (($cells = fgetcsv($fh, 0, $delimiter, '"', '')) !== false) {
            $out[] = array_map(fn ($v) => (string) $v, $cells);
        }
        fclose($fh);

        return array_map(fn ($r) => array_map(fn ($v) => mb_check_encoding((string) $v, 'UTF-8') ? (string) $v : mb_convert_encoding((string) $v, 'UTF-8', 'Windows-1252'), $r), $out);
    }

    /** @return list<list<string>> */
    private static function xlsx(string $path): array
    {
        $zip = new ZipArchive();
        if ($zip->open($path) !== true) {
            throw ValidationException::withMessages(['file' => 'This is not a valid .xlsx file.']);
        }
        $strings = [];
        if (($xml = $zip->getFromName('xl/sharedStrings.xml')) !== false) {
            $sst = new SimpleXMLElement($xml, LIBXML_NONET);
            foreach ($sst->si as $si) {
                $t = '';
                if (isset($si->t)) {
                    $t = (string) $si->t;
                }
                foreach ($si->r as $r) {
                    $t .= (string) $r->t;
                }
                $strings[] = $t;
            }
        }
        // date styles: numFmt ids 14-22 and custom formats with d/m/y
        $dateStyles = [];
        if (($xml = $zip->getFromName('xl/styles.xml')) !== false) {
            $st = new SimpleXMLElement($xml, LIBXML_NONET);
            $custom = [];
            foreach ($st->numFmts->numFmt ?? [] as $f) {
                $code = strtolower((string) $f['formatCode']);
                if (preg_match('/[dy]/', preg_replace('/"[^"]*"|\[[^\]]*\]/', '', $code) ?? '')) {
                    $custom[(int) $f['numFmtId']] = true;
                }
            }
            $i = 0;
            foreach ($st->cellXfs->xf ?? [] as $xf) {
                $id = (int) $xf['numFmtId'];
                $dateStyles[$i++] = ($id >= 14 && $id <= 22) || isset($custom[$id]);
            }
        }
        $sheet = $zip->getFromName('xl/worksheets/sheet1.xml');
        if ($sheet === false) {
            $wb = $zip->getFromName('xl/workbook.xml');
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = (string) $zip->getNameIndex($i);
                if (str_starts_with($name, 'xl/worksheets/sheet')) {
                    $sheet = $zip->getFromName($name);
                    break;
                }
            }
            unset($wb);
        }
        $zip->close();
        if ($sheet === false) {
            throw ValidationException::withMessages(['file' => 'No sheet found in the file.']);
        }
        $ws = new SimpleXMLElement($sheet, LIBXML_NONET);
        $out = [];
        foreach ($ws->sheetData->row as $row) {
            $cells = [];
            foreach ($row->c as $c) {
                $ref = (string) $c['r'];
                $col = self::colIndex(preg_replace('/\d+/', '', $ref) ?? 'A');
                $type = (string) $c['t'];
                $v = (string) $c->v;
                if ($type === 's') {
                    $v = $strings[(int) $v] ?? '';
                } elseif ($type === 'inlineStr') {
                    $v = (string) $c->is->t;
                } elseif ($type === 'b') {
                    $v = $v === '1' ? 'TRUE' : 'FALSE';
                } elseif ($v !== '' && is_numeric($v) && ($dateStyles[(int) $c['s']] ?? false)) {
                    $v = gmdate('Y-m-d', (int) round(((float) $v - 25569) * 86400));
                } elseif (is_numeric($v) && str_contains($v, 'E')) {
                    $v = number_format((float) $v, 0, '.', '');       // long numbers (Aadhaar, account) shown as 1.23E+11
                }
                $cells[$col] = $v;
            }
            if ($cells === []) {
                $out[] = [];
                continue;
            }
            $line = array_fill(0, max(array_keys($cells)) + 1, '');
            foreach ($cells as $i => $v) {
                $line[$i] = $v;
            }
            $out[] = $line;
        }

        return $out;
    }

    private static function colIndex(string $letters): int
    {
        $n = 0;
        foreach (str_split(strtoupper($letters)) as $ch) {
            $n = $n * 26 + (ord($ch) - 64);
        }

        return $n - 1;
    }
}
