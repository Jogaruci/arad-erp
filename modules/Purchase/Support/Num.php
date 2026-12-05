<?php

declare(strict_types=1);

namespace Modules\Purchase\Support;

final class Num
{
    /** "1200.0000" -> "1200", "0.7400" -> "0.74" */
    public static function plain(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        $s = (string) $value;

        return str_contains($s, '.') ? rtrim(rtrim($s, '0'), '.') : $s;
    }

    /** money with 2 decimals, more when the price has them (0.0045) */
    public static function money(mixed $value, int $min = 2): string
    {
        $v = (float) $value;
        $plain = self::plain($value) ?? '0';
        $decimals = str_contains($plain, '.') ? max($min, strlen(substr($plain, strpos($plain, '.') + 1))) : $min;

        return number_format($v, min($decimals, 6), '.', ',');
    }
}
