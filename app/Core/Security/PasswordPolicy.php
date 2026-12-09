<?php

declare(strict_types=1);

namespace App\Core\Security;

use Illuminate\Validation\Rules\Password;

/** Minimum password rules from the security settings – used by every form that sets a password (Password::defaults()). */
final class PasswordPolicy
{
    public static function rule(): Password
    {
        $s = SecuritySettings::all();
        $rule = Password::min(max(6, (int) $s['password_min']));
        if ($s['password_mixed']) {
            $rule->mixedCase();
        }
        if ($s['password_numbers']) {
            $rule->numbers();
        }
        if ($s['password_symbols']) {
            $rule->symbols();
        }

        return $rule;
    }

    /** What is wrong with a password (empty = it meets the rules). @return list<string> */
    public static function problems(string $password): array
    {
        $s = SecuritySettings::all();
        $out = [];
        if (mb_strlen($password) < max(6, (int) $s['password_min'])) {
            $out[] = 'at least ' . (int) $s['password_min'] . ' characters';
        }
        if ($s['password_mixed'] && (! preg_match('/\p{Lu}/u', $password) || ! preg_match('/\p{Ll}/u', $password))) {
            $out[] = 'upper and lower case letters';
        }
        if ($s['password_numbers'] && ! preg_match('/\pN/u', $password)) {
            $out[] = 'a digit';
        }
        if ($s['password_symbols'] && ! preg_match('/[\p{Z}\p{S}\p{P}]/u', $password)) {
            $out[] = 'a symbol (e.g. ! # % -)';
        }

        return $out;
    }

    public static function describe(): string
    {
        $s = SecuritySettings::all();
        $parts = ['at least ' . (int) $s['password_min'] . ' characters'];
        if ($s['password_mixed']) {
            $parts[] = 'upper and lower case letters';
        }
        if ($s['password_numbers']) {
            $parts[] = 'a digit';
        }
        if ($s['password_symbols']) {
            $parts[] = 'a symbol';
        }

        return 'The password needs ' . implode(', ', $parts) . '.';
    }

    /** A random password that meets the rules (for accounts created by HR / import). */
    public static function generate(): string
    {
        $s = SecuritySettings::all();
        $len = max(10, (int) $s['password_min']);
        $lower = 'abcdefghjkmnpqrstuvwxyz';
        $upper = 'ABCDEFGHJKLMNPQRSTUVWXYZ';
        $digits = '23456789';
        $symbols = '!#%+-=?@';
        $all = $lower . $upper . $digits . ($s['password_symbols'] ? $symbols : '');
        $pick = fn (string $set) => $set[random_int(0, strlen($set) - 1)];
        $chars = [$pick($lower), $pick($upper), $pick($digits)];
        if ($s['password_symbols']) {
            $chars[] = $pick($symbols);
        }
        while (count($chars) < $len) {
            $chars[] = $pick($all);
        }
        for ($i = count($chars) - 1; $i > 0; $i--) {
            $j = random_int(0, $i);
            [$chars[$i], $chars[$j]] = [$chars[$j], $chars[$i]];
        }

        return implode('', $chars);
    }
}
