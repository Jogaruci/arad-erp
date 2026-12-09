<?php

declare(strict_types=1);

namespace Modules\Hr\Support;

use RuntimeException;

/** Reads what a PDF needs from a TrueType font: name, box, ascent / descent and the widths of the Windows-1252 characters. */
final class TtfMetrics
{
    /** @return array{name: string, bbox: list<int>, ascent: int, descent: int, cap: int, widths: list<int>} (1/1000 em) */
    public static function read(string $path): array
    {
        $d = @file_get_contents($path);
        if ($d === false || strlen($d) < 12) {
            throw new RuntimeException("Font not readable: {$path}");
        }
        $tag = substr($d, 0, 4);
        if ($tag !== "\x00\x01\x00\x00" && $tag !== 'true') {
            throw new RuntimeException('Only TrueType fonts (.ttf) can be used, not OpenType/CFF (.otf).');
        }
        $u16 = fn (int $o) => unpack('n', $d, $o)[1];
        $i16 = fn (int $o) => ($v = unpack('n', $d, $o)[1]) >= 0x8000 ? $v - 0x10000 : $v;
        $u32 = fn (int $o) => unpack('N', $d, $o)[1];
        $tables = [];
        $num = $u16(4);
        for ($i = 0; $i < $num; $i++) {
            $o = 12 + $i * 16;
            $tables[substr($d, $o, 4)] = $u32($o + 8);
        }
        foreach (['head', 'hhea', 'hmtx', 'cmap'] as $t) {
            if (! isset($tables[$t])) {
                throw new RuntimeException("Font table {$t} missing.");
            }
        }
        $head = $tables['head'];
        $upm = $u16($head + 18) ?: 1000;
        $k = 1000 / $upm;
        $bbox = [(int) round($i16($head + 36) * $k), (int) round($i16($head + 38) * $k), (int) round($i16($head + 40) * $k), (int) round($i16($head + 42) * $k)];
        $hhea = $tables['hhea'];
        $ascent = (int) round($i16($hhea + 4) * $k);
        $descent = (int) round(-$i16($hhea + 6) * $k);
        $numMetrics = $u16($hhea + 34);
        $cap = $ascent;
        if (isset($tables['OS/2']) && $u16($tables['OS/2']) >= 2) {
            $cap = (int) round($i16($tables['OS/2'] + 88) * $k) ?: $ascent;
        }
        $hmtx = $tables['hmtx'];
        $advance = function (int $glyph) use ($u16, $hmtx, $numMetrics, $k): int {
            $g = min($glyph, $numMetrics - 1);

            return (int) round($u16($hmtx + $g * 4) * $k);
        };

        // cmap: Windows Unicode BMP (3,1) format 4
        $cmap = $tables['cmap'];
        $sub = null;
        for ($i = 0, $n = $u16($cmap + 2); $i < $n; $i++) {
            $o = $cmap + 4 + $i * 8;
            if ($u16($o) === 3 && in_array($u16($o + 2), [1, 0], true)) {
                $sub = $cmap + $u32($o + 4);
                if ($u16($sub) === 4) {
                    break;
                }
                $sub = null;
            }
        }
        if ($sub === null) {
            throw new RuntimeException('The font has no Unicode character map.');
        }
        $segX2 = $u16($sub + 6);
        $ends = $sub + 14;
        $starts = $ends + $segX2 + 2;
        $deltas = $starts + $segX2;
        $offsets = $deltas + $segX2;
        $glyphOf = function (int $cp) use ($u16, $segX2, $ends, $starts, $deltas, $offsets): int {
            for ($s = 0; $s < $segX2; $s += 2) {
                if ($cp > $u16($ends + $s)) {
                    continue;
                }
                $start = $u16($starts + $s);
                if ($cp < $start) {
                    return 0;
                }
                $delta = $u16($deltas + $s);
                $ro = $u16($offsets + $s);
                if ($ro === 0) {
                    return ($cp + $delta) & 0xFFFF;
                }
                $g = $u16($offsets + $s + $ro + 2 * ($cp - $start));

                return $g === 0 ? 0 : ($g + $delta) & 0xFFFF;
            }

            return 0;
        };

        $widths = [];
        for ($c = 32; $c <= 255; $c++) {
            $ch = @iconv('Windows-1252', 'UTF-32BE', chr($c));
            $cp = $ch !== false && strlen($ch) === 4 ? unpack('N', $ch)[1] : 0;
            $widths[] = $cp ? $advance($glyphOf($cp)) : $advance(0);
        }

        $name = pathinfo($path, PATHINFO_FILENAME);

        return ['name' => $name, 'bbox' => $bbox, 'ascent' => $ascent, 'descent' => $descent, 'cap' => $cap, 'widths' => $widths];
    }
}
