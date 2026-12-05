<?php

declare(strict_types=1);

namespace Modules\Inventory\Import;

/**
 * Reads technical values out of item names of the old system, e.g.
 *   "Resistor 1.5k/5% 333mW 0603 (V)"          -> resistance 1.5k, tolerance 5, power 333mW
 *   "Capacitor ceramic 100nF/50V X7R ±10% 0402" -> capacitance 100n, voltage 50V, dielectric X7R, tolerance 10
 *   "Inductor 4.7uH 700mA 0805"                 -> inductance 4.7u, current 700mA
 * Only values that are clearly recognisable are returned; the import shows them
 * in a preview before anything is saved.
 */
final class NameParser
{
    /** Chip sizes: a name or package with one of these is SMD. */
    public const CHIP_SIZES = ['01005', '0201', '0402', '0603', '0805', '1206', '1210', '1808', '1812', '2010', '2220', '2512'];

    /**
     * @return array{type: ?string, attributes: array<string, string>, mounting: ?string, package: ?string}
     */
    public static function parse(string $name, ?string $legacyCategory = null): array
    {
        $n = ' ' . preg_replace('/\s+/u', ' ', $name) . ' ';
        $lower = mb_strtolower($n . ' ' . ($legacyCategory ?? ''));
        $attributes = [];
        $type = null;

        if (preg_match('/^\s*resistor\b/i', $n) || str_contains($lower, 'resistors')) {
            $type = 'resistor';
            // "Resistor 1.5k/1%", "Resistor 47 Ohm/1%", "Resistor 0.005 Ohm", "Resistor 4k7"
            if (preg_match('/resistor\s+(\d+(?:[.,]\d+)?)\s*([kKmMR]?)(\d*)\s*(?:ohms?|Ω)?(?=[\s\/,]|$)/iu', $n, $m)) {
                $value = str_replace(',', '.', $m[1]);
                $prefix = $m[2] === 'K' ? 'k' : ($m[2] === 'R' || $m[2] === 'r' ? '' : $m[2]);
                $attributes['resistance'] = $m[3] !== '' && $m[2] !== ''
                    ? $value . '.' . $m[3] . $prefix        // 4k7 -> 4.7k
                    : $value . $prefix;
            }
            if ($p = self::power($n)) {
                $attributes['power'] = $p;
            }
        } elseif (preg_match('/^\s*capacitor\b/i', $n) || str_contains($lower, 'capacitors')) {
            $type = 'capacitor';
            if (preg_match('/(\d+(?:[.,]\d+)?)\s*([pnuµμm])F\b/u', $n, $m)) {
                $attributes['capacitance'] = str_replace(',', '.', $m[1]) . ($m[2] === 'µ' || $m[2] === 'μ' ? 'u' : $m[2]);
            }
            if (preg_match('/(?:\/|\s)(\d+(?:[.,]\d+)?)\s*(k?)V\b/u', $n, $m)) {
                $attributes['voltage'] = str_replace(',', '.', $m[1]) . $m[2];
            }
            if (preg_match('/\b(X7R|X5R|X7S|X6S|X8R|Y5V|Z5U|NP0|NPO|C0G|COG)\b/i', $n, $m)) {
                $d = strtoupper($m[1]);
                $attributes['dielectric'] = in_array($d, ['NP0', 'NPO', 'C0G', 'COG'], true) ? 'C0G/NP0' : $d;
            } elseif (preg_match('/electroly|elco/i', $lower)) {
                $attributes['dielectric'] = 'Electrolytic';
            } elseif (preg_match('/tantal/i', $lower)) {
                $attributes['dielectric'] = 'Tantalum';
            }
        } elseif (preg_match('/^\s*inductor\b/i', $n)) {
            $type = 'inductor';
            if (preg_match('/(\d+(?:[.,]\d+)?)\s*([nuµμm])H\b/u', $n, $m)) {
                $attributes['inductance'] = str_replace(',', '.', $m[1]) . ($m[2] === 'µ' || $m[2] === 'μ' ? 'u' : $m[2]);
            }
            if ($c = self::current($n)) {
                $attributes['current'] = $c;
            }
        } elseif (preg_match('/^\s*(zener\s+)?diode\b/i', $n) || preg_match('/diodes/i', (string) $legacyCategory)) {
            $type = 'diode';
            if (preg_match('/zener/i', $lower)) {
                $attributes['diode_type'] = 'Zener';
            } elseif (preg_match('/schott?ky|shotky/i', $lower)) {
                $attributes['diode_type'] = 'Schottky';
            } elseif (preg_match('/\btvs\b/i', $lower)) {
                $attributes['diode_type'] = 'TVS';
            }
            if (preg_match('/\s(\d+(?:[.,]\d+)?)\s*(k?)V\b/u', $n, $m)) {
                $attributes['voltage'] = str_replace(',', '.', $m[1]) . $m[2];
            }
            if ($c = self::current($n)) {
                $attributes['current'] = $c;
            }
        }

        // tolerance: "±10%", "/1%", " 5%"
        if ($type !== null && preg_match('/(?:±\s*|\/|\s)(\d+(?:[.,]\d+)?)\s*%/u', $n, $m)) {
            $attributes['tolerance'] = str_replace(',', '.', $m[1]);
        }

        $package = null;
        foreach (self::CHIP_SIZES as $size) {
            if (preg_match('/(?<![\d.x])' . $size . '(?![\d.x])/i', $n)) {
                $package = $size;
                break;
            }
        }

        $mounting = null;
        if (preg_match('/\bSMD\b/i', $n) || $package !== null) {
            $mounting = 'SMD';
        } elseif (preg_match('/\bTH\b|through[- ]hole|axial|radial/i', $n)) {
            $mounting = 'TH';
        }

        return ['type' => $type, 'attributes' => $attributes, 'mounting' => $mounting, 'package' => $package];
    }

    /** Removes the inventory-check marks "(V)", "(V1)", "(V2)" and extra spaces. */
    public static function cleanName(string $name): string
    {
        $name = preg_replace('/\s*\(\s*V\d*\s*\)\s*/iu', ' ', $name) ?? $name;

        return trim(preg_replace('/\s+/u', ' ', $name) ?? $name);
    }

    private static function power(string $n): ?string
    {
        // "333mW", "0.25W", "3W", "750 mW"
        if (preg_match('/(?:\/|\s)(\d+(?:[.,]\d+)?)\s*(m?)W\b/u', $n, $m)) {
            return str_replace(',', '.', $m[1]) . $m[2];
        }

        return null;
    }

    private static function current(string $n): ?string
    {
        // "5.5A", "700mA", "350MA"
        if (preg_match('/\s(\d+(?:[.,]\d+)?)\s*(m|M)?A\b/u', $n, $m)) {
            return str_replace(',', '.', $m[1]) . (($m[2] ?? '') !== '' ? 'm' : '');
        }

        return null;
    }
}
