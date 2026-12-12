<?php

declare(strict_types=1);

namespace App\Core\Support;

final class CompanyFields
{
    /** key => label (all text; the logo is a data: URI) */
    public const LABELS = [
        'name' => 'Company name',
        'address' => 'Address (registered / billing)',
        'pin_code' => 'PIN code',
        'phone' => 'Phone',
        'email' => 'Email',
        'website' => 'Website',
        'gstin' => 'GSTIN',
        'udyam' => 'UDYAM',
        'iec' => 'IEC',
        'delivery_name' => 'Delivery: company / site name',
        'delivery_address' => 'Delivery address',
        'delivery_pin_code' => 'Delivery PIN code',
        'delivery_gstin' => 'Delivery GSTIN',
        'lut' => 'LUT (only on export invoices)',
        'bank_account' => 'Account number',
        'bank_name' => 'Bank name',
        'bank_micr' => 'MICR code',
        'bank_ifsc' => 'IFSC code / RTGS code',
        'bank_swift' => 'SWIFT',
        'document_footer' => 'Footer on documents',
    ];

    public const KEYS = ['name', 'address', 'pin_code', 'phone', 'email', 'website', 'gstin', 'udyam', 'iec',
        'delivery_name', 'delivery_address', 'delivery_pin_code', 'delivery_gstin', 'lut',
        'bank_account', 'bank_name', 'bank_micr', 'bank_ifsc', 'bank_swift', 'document_footer', 'logo'];

    /** The account is always a current account: printed under the account number. */
    public const ACCOUNT_TYPE = 'TYPE OF ACCOUNT - CURRENT';

    /** Bank details as printed (e.g. on a proforma invoice); '' when no account number / bank. */
    public static function bankBlock(array $c): string
    {
        if (trim((string) ($c['bank_account'] ?? '')) === '' && trim((string) ($c['bank_name'] ?? '')) === '') {
            return '';
        }
        $lines = [];
        foreach (['bank_name' => 'BANK NAME', 'bank_account' => 'ACCOUNT NUMBER', 'bank_micr' => 'MICR CODE', 'bank_ifsc' => 'IFSC Code / RTGS Code', 'bank_swift' => 'SWIFT'] as $k => $label) {
            if (trim((string) ($c[$k] ?? '')) !== '') {
                $lines[] = $label . ': ' . trim((string) $c[$k]);
            }
            if ($k === 'bank_account') {
                $lines[] = self::ACCOUNT_TYPE;
            }
        }

        return implode("\n", $lines);
    }
}
