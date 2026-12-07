<?php

declare(strict_types=1);

namespace Modules\Inventory\Support;

use InvalidArgumentException;

/**
 * Parses and formats engineering values with SI prefixes.
 *
 *   SiValue::parse('10k')      -> 10000
 *   SiValue::parse('4k7')      -> 4700      (European notation)
 *   SiValue::parse('4R7')      -> 4.7
 *   SiValue::parse('100nF', 'F') -> 1.0E-7
 *   SiValue::parse('125mW', 'W') -> 0.125
 *   SiValue::format(0.125, 'W') -> '125mW'
 *   SiValue::format(10000)      -> '10k'
 *
 * Note: 'm' = milli, 'M' = mega (case-sensitive), 'u', 'µ', 'μ' = micro.
 */
final class SiValue
{
    /** @var array<string, int> prefix => exponent */
    private const PREFIXES = [
        'p' => -12, 'n' => -9, 'u' => -6, 'µ' => -6, 'μ' => -6, 'm' => -3,
        'R' => 0, 'r' => 0, 'k' => 3, 'K' => 3, 'M' => 6, 'G' => 9, 'T' => 12,
    ];

    /** @var array<int, string> exponent => prefix used when formatting */
    private const FORMAT_PREFIXES = [
        -12 => 'p', -9 => 'n', -6 => 'u', -3 => 'm', 0 => '', 3 => 'k', 6 => 'M', 9 => 'G', 12 => 'T',
    ];

    public static function parse(string $input, ?string $unit = null): float
    {
        $s = trim(str_replace([' ', ','], ['', '.'], $input));

        // strip the unit symbol (and common aliases) from the end
        if ($unit !== null && $unit !== '') {
            foreach (self::unitAliases($unit) as $alias) {
                if ($alias !== '' && str_ends_with(mb_strtolower($s), mb_strtolower($alias))) {
                    $s = mb_substr($s, 0, mb_strlen($s) - mb_strlen($alias));
                    break;
                }
            }
        }

        if ($s === '') {
            throw new InvalidArgumentException("Empty value: '{$input}'");
        }

        $prefixClass = 'pnuµμmRrkKMGT';

        // 4k7, 4R7, 2M2: prefix used as decimal point
        if (preg_match('/^([0-9]+)([' . $prefixClass . '])([0-9]+)$/u', $s, $m)) {
            return (float) ($m[1] . '.' . $m[3]) * (10 ** self::PREFIXES[$m[2]]);
        }

        // 10k, 100n, 0.125, 1e-3, 4.7u
        if (preg_match('/^([+-]?[0-9]*\.?[0-9]+(?:[eE][+-]?[0-9]+)?)([' . $prefixClass . ']?)$/u', $s, $m)) {
            $exp = $m[2] === '' ? 0 : self::PREFIXES[$m[2]];

            return (float) $m[1] * (10 ** $exp);
        }

        throw new InvalidArgumentException("Cannot parse value '{$input}'");
    }

    public static function tryParse(string $input, ?string $unit = null): ?float
    {
        try {
            return self::parse($input, $unit);
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    public static function format(float $value, string $unit = '', int $maxDecimals = 3, ?string $quantity = null): string
    {
        if ($value == 0.0) {
            return '0' . $unit;
        }
        // capacitance as used in electronics: pF / nF below 1 µF, µF up to 10 000 µF, above that farads (0.022F, 1F, 5.5F) – never mF
        if (($quantity ?? $unit) === 'F' && abs($value) >= 1e-6 * 0.9999995) {
            if (abs($value) <= 0.01 * 1.0000005) {
                return rtrim(rtrim(number_format($value * 1e6, $maxDecimals, '.', ''), '0'), '.') . 'µ' . $unit;
            }

            return rtrim(rtrim(number_format($value, max($maxDecimals, 4), '.', ''), '0'), '.') . $unit;
        }

        $exp = (int) floor(log10(abs($value)) / 3) * 3;
        $exp = max(-12, min(12, $exp));
        $mantissa = $value / (10 ** $exp);

        // rounding may push 999.9995 to 1000
        if (abs(round($mantissa, $maxDecimals)) >= 1000 && $exp < 12) {
            $exp += 3;
            $mantissa = $value / (10 ** $exp);
        }

        $number = rtrim(rtrim(number_format($mantissa, $maxDecimals, '.', ''), '0'), '.');

        return $number . self::FORMAT_PREFIXES[$exp] . $unit;
    }

    /** @return list<string> */
    private static function unitAliases(string $unit): array
    {
        return match ($unit) {
            'Ω' => ['Ω', 'ohm', 'ohms', 'R'],
            'F' => ['F'],
            '°C' => ['°C', 'C'],
            default => [$unit],
        };
    }
}
