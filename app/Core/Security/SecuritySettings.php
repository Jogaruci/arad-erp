<?php

declare(strict_types=1);

namespace App\Core\Security;

use App\Core\Support\Settings;
use Throwable;

/** Account security settings (Administration → Security). */
final class SecuritySettings
{
    public const DEFAULTS = [
        'password_min' => 10,            // characters
        'password_mixed' => true,        // upper and lower case letters
        'password_numbers' => true,      // at least one digit
        'password_symbols' => false,     // at least one symbol
        'weak_password_change' => true,  // a password that no longer meets the rules must be changed right after login
        'session_minutes' => 120,        // logged out after this many minutes without activity
        'code_minutes' => 10,            // validity of the e-mailed login code
        'remember_days' => 30,           // after the code, do not ask again in the same browser for N days (0 = every login)
    ];

    /** @var array<string, mixed>|null */
    private static ?array $cache = null;

    /** @return array<string, mixed> */
    public static function all(): array
    {
        if (self::$cache === null) {
            try {
                self::$cache = array_merge(self::DEFAULTS, array_intersect_key((array) Settings::get('core', 'security', []), self::DEFAULTS));
            } catch (Throwable) {
                self::$cache = self::DEFAULTS;      // before the first migration
            }
        }

        return self::$cache;
    }

    public static function get(string $key): mixed
    {
        return self::all()[$key] ?? null;
    }

    /** @param array<string, mixed> $values */
    public static function put(array $values, ?int $userId): void
    {
        Settings::put('core', 'security', array_intersect_key($values, self::DEFAULTS) + self::all(), $userId);
        self::$cache = null;
    }
}
