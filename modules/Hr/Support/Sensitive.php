<?php

declare(strict_types=1);

namespace Modules\Hr\Support;

use Illuminate\Support\Facades\Crypt;
use Throwable;

/** PAN, Aadhaar, bank account: stored encrypted (APP_KEY), shown masked without the right hr.employee.sensitive. */
final class Sensitive
{
    public static function encrypt(?string $plain): ?string
    {
        $plain = $plain === null ? '' : preg_replace('/\s+/', '', trim($plain));

        return $plain === '' ? null : Crypt::encryptString($plain);
    }

    public static function decrypt(?string $cipher): ?string
    {
        if ($cipher === null || $cipher === '') {
            return null;
        }
        try {
            return Crypt::decryptString($cipher);
        } catch (Throwable) {
            return null;
        }
    }

    /** "XXXXXX1234" – only the last 4 characters. */
    public static function mask(?string $plain): ?string
    {
        if ($plain === null || $plain === '') {
            return null;
        }
        $n = mb_strlen($plain);

        return $n <= 4 ? str_repeat('•', $n) : str_repeat('•', $n - 4) . mb_substr($plain, -4);
    }

    public static function show(?string $cipher, bool $full): ?string
    {
        $plain = self::decrypt($cipher);

        return $full ? $plain : self::mask($plain);
    }
}
