<?php

declare(strict_types=1);

namespace Modules\Hr\Support;

use App\Core\Support\Settings;

/** HR settings with their defaults (stored in the settings table, module "hr"). */
final class HrSettings
{
    public const DEFAULTS = [
        'timezone' => 'Asia/Kolkata',
        'employee.code_prefix' => 'EMP',
        // extra employee fields: [{key, label, type: text|number|date|select, options: [..]}]
        'employee.custom_fields' => [],
        'payroll.pf' => ['rate_employee' => 12, 'rate_employer' => 12, 'wage_ceiling' => 15000, 'apply_ceiling' => true],
        'payroll.esi' => ['rate_employee' => 0.75, 'rate_employer' => 3.25, 'gross_limit' => 21000],
        // Professional Tax slabs on the monthly gross: [{from, to (null = no limit), amount, february (optional)}]
        'payroll.pt' => ['state' => '', 'slabs' => []],
        'payroll.rounding' => 'rupee',          // rupee | paise (net pay and statutory amounts)
        'payroll.absent_is_lop' => false,        // attendance reduces pay: absent / no record = unpaid day, half day = half unpaid
        'payslip.email_subject' => 'Payslip for {month} – {company}',
        'payslip.email_body' => "Dear {name},\n\nPlease find attached your payslip for {month}.\n\nRegards,\n{company}",
        'payslip.footer' => 'This is a computer-generated payslip and does not require a signature.',
        'attendance.web' => true,                // "Check in" button in My HR
        'attendance.web_location' => 'record',   // off | record | required (inside a work location)
        'attendance.mobile' => false,            // phone app /attend (Check in / out)
        'attendance.nfc' => false,               // NFC reader at the entrance (API)
        'expense.self_approval' => false,        // an approver may approve own claims
        'idcard' => [
            'color' => '#57ace9',
            'valid_years' => 2,
            'show_blood_group' => true,
            'show_emergency' => true,
            'show_phone' => false,
            'back_text' => "This card is the property of the company and must be shown on request.\nIf found, please return it to the address below.",
        ],
    ];

    public static function get(string $key): mixed
    {
        $default = self::DEFAULTS[$key] ?? null;
        $value = Settings::get('hr', $key, $default);
        if (is_array($default) && is_array($value) && ! array_is_list($default)) {
            return array_replace($default, $value);
        }

        return $value;
    }

    public static function put(string $key, mixed $value, ?int $userId): void
    {
        Settings::put('hr', $key, $value, $userId);
    }

    /** @return array<string, mixed> */
    public static function all(): array
    {
        $out = [];
        foreach (array_keys(self::DEFAULTS) as $k) {
            $out[$k] = self::get($k);
        }

        return $out;
    }

    public static function tz(): string
    {
        $tz = (string) self::get('timezone');

        return in_array($tz, timezone_identifiers_list(), true) ? $tz : 'Asia/Kolkata';
    }

    /** Round money as set (rupee or paise). */
    public static function money(float $v): float
    {
        return self::get('payroll.rounding') === 'paise' ? round($v, 2) : round($v);
    }
}
