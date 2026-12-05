<?php

declare(strict_types=1);

namespace App\Core\Support;

use Illuminate\Support\Facades\DB;

/** Read / write rows of the "settings" table (per module, JSON values). */
final class Settings
{
    public static function get(string $module, string $key, mixed $default = null): mixed
    {
        $value = DB::table('settings')->where('module_code', $module)->where('key', $key)->value('value');

        return $value === null ? $default : json_decode((string) $value, true);
    }

    public static function put(string $module, string $key, mixed $value, ?int $userId = null): void
    {
        DB::table('settings')->upsert(
            [['module_code' => $module, 'key' => $key, 'value' => json_encode($value, JSON_UNESCAPED_UNICODE), 'updated_by' => $userId, 'updated_at' => now()]],
            ['module_code', 'key'],
            ['value', 'updated_by', 'updated_at']
        );
    }

    /** Company details for document headers (PO, RFQ, invoices). @return array<string, string> */
    public static function company(): array
    {
        return array_merge(array_fill_keys(CompanyFields::KEYS, ''), (array) self::get('core', 'company', []));
    }
}
