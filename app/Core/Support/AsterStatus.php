<?php

declare(strict_types=1);

namespace App\Core\Support;

use Illuminate\Support\Facades\DB;

/**
 * Is Aster Data connected? Aster Data has no fixed address, so the ERP cannot call it: it is "connected"
 * when it contacted the API (serials or GET /api/v1/ping) within the last few minutes with a valid
 * token that may send serial numbers.
 */
final class AsterStatus
{
    public const ONLINE_MINUTES = 3;

    /** @return array{online: bool, last_seen: ?string} */
    public static function get(): array
    {
        $last = DB::table('api_tokens')->whereNull('revoked_at')->whereRaw("'serials.write' = ANY (abilities)")->max('last_used_at');
        $ts = $last ? strtotime((string) $last) : null;

        return [
            'online' => $ts !== null && $ts >= time() - self::ONLINE_MINUTES * 60,
            'last_seen' => $ts ? date('c', $ts) : null,
        ];
    }
}
