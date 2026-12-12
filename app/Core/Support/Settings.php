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

    /**
     * Company details for document headers (PO, RFQ, invoices). The PIN codes are added to the addresses
     * ("…\nPIN: 560099"), so every document prints them. @return array<string, string>
     */
    public static function company(): array
    {
        $c = self::companyRaw();
        foreach (['address' => 'pin_code', 'delivery_address' => 'delivery_pin_code'] as $address => $pin) {
            if (trim((string) $c[$pin]) !== '' && trim((string) $c[$address]) !== '') {
                $c[$address] = rtrim((string) $c[$address]) . "\nPIN: " . trim((string) $c[$pin]);
            }
        }

        return $c;
    }

    /** As saved (the addresses without the PIN codes) – for the Company settings page. @return array<string, string> */
    public static function companyRaw(): array
    {
        return array_merge(array_fill_keys(CompanyFields::KEYS, ''), (array) self::get('core', 'company', []));
    }
}
