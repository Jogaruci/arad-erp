<?php

declare(strict_types=1);

namespace Modules\Inventory\Import;

use RuntimeException;
use XMLReader;
use ZipArchive;

/**
 * Minimal reader for the first worksheet of an .xlsx file (no extra libraries).
 * Returns rows as arrays indexed from 0; empty cells are null.
 */
final class XlsxReader
{
    /** @return list<list<mixed>> */
    public static function rows(string $path): array
    {
        $zip = new ZipArchive();
        if ($zip->open($path) !== true) {
            throw new RuntimeException('The file is not a valid .xlsx workbook.');
        }

        try {
            $strings = self::sharedStrings($zip);
            $sheetPath = self::firstSheetPath($zip);
            $xml = $zip->getFromName($sheetPath);
            if ($xml === false) {
                throw new RuntimeException('The workbook has no worksheet.');
            }
        } finally {
            $zip->close();
        }

        $reader = new XMLReader();
        $reader->XML($xml, null, LIBXML_NONET | LIBXML_COMPACT);

        $rows = [];
        $row = null;
        while ($reader->read()) {
            if ($reader->nodeType === XMLReader::ELEMENT && $reader->localName === 'row') {
                $row = [];
                if ($reader->isEmptyElement) {
                    $rows[] = $row;
                    $row = null;
                }
            } elseif ($reader->nodeType === XMLReader::END_ELEMENT && $reader->localName === 'row') {
                $rows[] = self::fill($row ?? []);
                $row = null;
            } elseif ($reader->nodeType === XMLReader::ELEMENT && $reader->localName === 'c' && $row !== null) {
                $ref = (string) $reader->getAttribute('r');
                $type = (string) $reader->getAttribute('t');
                $col = self::columnIndex($ref, count($row));
                $cell = $reader->readOuterXml();
                $value = null;
                if (preg_match('#<(?:\w+:)?v>(.*?)</(?:\w+:)?v>#s', $cell, $m)) {
                    $value = html_entity_decode($m[1], ENT_QUOTES | ENT_XML1, 'UTF-8');
                } elseif (preg_match_all('#<(?:\w+:)?t[^>]*>(.*?)</(?:\w+:)?t>#s', $cell, $m)) {
                    $value = html_entity_decode(implode('', $m[1]), ENT_QUOTES | ENT_XML1, 'UTF-8');
                }
                if ($value !== null) {
                    $value = match ($type) {
                        's' => $strings[(int) $value] ?? '',
                        'b' => $value === '1',
                        'str', 'inlineStr' => $value,
                        default => is_numeric($value) ? $value + 0 : $value,
                    };
                }
                $row[$col] = $value;
            }
        }
        $reader->close();

        return $rows;
    }

    /** @param array<int, mixed> $row @return list<mixed> */
    private static function fill(array $row): array
    {
        if ($row === []) {
            return [];
        }
        $out = array_fill(0, max(array_keys($row)) + 1, null);
        foreach ($row as $i => $v) {
            $out[$i] = $v;
        }

        return $out;
    }

    private static function columnIndex(string $ref, int $fallback): int
    {
        if (! preg_match('/^([A-Z]+)/', $ref, $m)) {
            return $fallback;
        }
        $n = 0;
        foreach (str_split($m[1]) as $ch) {
            $n = $n * 26 + (ord($ch) - 64);
        }

        return $n - 1;
    }

    /** @return list<string> */
    private static function sharedStrings(ZipArchive $zip): array
    {
        $xml = $zip->getFromName('xl/sharedStrings.xml');
        if ($xml === false) {
            return [];
        }
        $strings = [];
        $reader = new XMLReader();
        $reader->XML($xml, null, LIBXML_NONET | LIBXML_COMPACT);
        while ($reader->read()) {
            if ($reader->nodeType === XMLReader::ELEMENT && $reader->localName === 'si') {
                $si = $reader->readOuterXml();
                preg_match_all('#<(?:\w+:)?t[^>]*>(.*?)</(?:\w+:)?t>#s', $si, $m);
                $strings[] = html_entity_decode(implode('', $m[1]), ENT_QUOTES | ENT_XML1, 'UTF-8');
            }
        }
        $reader->close();

        return $strings;
    }

    private static function firstSheetPath(ZipArchive $zip): string
    {
        $workbook = (string) $zip->getFromName('xl/workbook.xml');
        $rels = (string) $zip->getFromName('xl/_rels/workbook.xml.rels');
        if (preg_match('#<(?:\w+:)?sheet\b[^>]*\br:id="([^"]+)"#', $workbook, $m)
            && preg_match('#<Relationship\b[^>]*Id="' . preg_quote($m[1], '#') . '"[^>]*Target="([^"]+)"#', $rels, $t)) {
            $target = ltrim($t[1], '/');

            return str_starts_with($target, 'xl/') ? $target : 'xl/' . $target;
        }

        return 'xl/worksheets/sheet1.xml';
    }
}
