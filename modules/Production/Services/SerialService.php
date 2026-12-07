<?php

declare(strict_types=1);

namespace Modules\Production\Services;

use App\Core\Support\Settings;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Serial numbers of finished products.
 *
 * Format (per product): <prefix><running number with N digits>, e.g.
 *   AG-221-LT4-IN- + 10 digits  -> AG-221-LT4-IN-0000000001
 *   AMB-4I-4O-     + 6 digits   -> AMB-4I-4O-000001
 * Without a prefix / digits set, any text is accepted.
 * Numbers are unique in the whole company (case-insensitive).
 */
final class SerialService
{
    public const MAX_BATCH = 5000;

    /** Data sent by Aster Data with a serial number (key => label), in display order. Other keys are kept as sent. */
    public const ATTRIBUTES = [
        'imei1' => 'IMEI 1',
        'imei2' => 'IMEI 2',
        'eth_mac1' => 'ETH MAC 1',
        'eth_mac2' => 'ETH MAC 2',
        'wifi_mac' => 'WiFi MAC',
        'internal_serial' => 'Internal serial no.',
        'unique_number' => 'Unique number',
        'pcb_number' => 'PCB number',
        'model' => 'Model',
        'firmware_version' => 'Firmware',
        'boot_version' => 'Boot version',
        'lan_ip' => 'LAN IP',
        'test_date' => 'Test date',
        'tester_id' => 'Tester ID',
    ];

    /** values that must not repeat on two products */
    public const UNIQUE_ATTRIBUTES = ['imei1', 'imei2', 'eth_mac1', 'eth_mac2', 'wifi_mac', 'unique_number'];

    private const ALIASES = [
        'imei' => 'imei1', 'imei_1' => 'imei1', 'imei_2' => 'imei2',
        'mac' => 'eth_mac1', 'eth_mac' => 'eth_mac1', 'eth_mac_1' => 'eth_mac1', 'ethmac1' => 'eth_mac1', 'eth_mac_2' => 'eth_mac2', 'ethmac2' => 'eth_mac2',
        'wifi' => 'wifi_mac', 'wifimac' => 'wifi_mac', 'wlan_mac' => 'wifi_mac',
        'serial' => 'internal_serial', 'serial_number' => 'internal_serial', 'sn' => 'internal_serial', 'internal_sn' => 'internal_serial',
        'unique' => 'unique_number', 'uid' => 'unique_number', 'unique_no' => 'unique_number', 'unique_id' => 'unique_number',
        'pid_number' => 'pid', 'pid_no' => 'pid',
        'pcb' => 'pcb_number', 'pcb_no' => 'pcb_number', 'pcb_serial' => 'pcb_number',
        'fw' => 'firmware_version', 'firmware' => 'firmware_version', 'fw_version' => 'firmware_version', 'firmware_ver' => 'firmware_version',
        'boot' => 'boot_version', 'bootloader' => 'boot_version', 'boot_ver' => 'boot_version',
        'ip' => 'lan_ip', 'lan' => 'lan_ip', 'ip_address' => 'lan_ip',
        'tester' => 'tester_id', 'testdate' => 'test_date', 'tested_at' => 'test_date',
    ];

    /**
     * Same names and formats every time: "ETH MAC 1" -> eth_mac1, MAC -> AA:BB:CC:DD:EE:FF, IMEI -> digits only.
     *
     * @param array<string, mixed> $attrs
     * @return array<string, string>
     */
    public function normalizeAttributes(array $attrs): array
    {
        $out = [];
        foreach ($attrs as $k => $v) {
            if ($v === null || is_array($v) || is_object($v)) {
                continue;
            }
            $key = trim((string) preg_replace('/[^a-z0-9]+/', '_', strtolower(trim((string) $k))), '_');
            $key = self::ALIASES[$key] ?? $key;
            if ($key === '') {
                continue;
            }
            $val = trim((string) $v);
            if ($val === '') {
                continue;
            }
            if (str_contains($key, 'mac')) {
                $hex = strtoupper((string) preg_replace('/[^0-9A-Fa-f]/', '', $val));
                if (strlen($hex) === 12) {
                    $val = implode(':', str_split($hex, 2));
                }
            } elseif (str_starts_with($key, 'imei')) {
                $digits = (string) preg_replace('/\D/', '', $val);
                $val = $digits !== '' ? $digits : $val;
            } elseif ($key === 'unique_number' || $key === 'pid') {
                $val = strtoupper($val);
            }
            $out[$key] = mb_substr($val, 0, 500);
        }

        return $out;
    }

    /** IMEI / MAC / unique number already on another serial number? */
    public function duplicateAttribute(array $attrs, ?int $exceptSerialId): ?string
    {
        foreach (self::UNIQUE_ATTRIBUTES as $key) {
            if (! isset($attrs[$key])) {
                continue;
            }
            $other = DB::table('prd_serials')->whereRaw('attributes ->> ? = ?', [$key, $attrs[$key]])
                ->when($exceptSerialId, fn ($q) => $q->where('id', '<>', $exceptSerialId))->value('serial');
            if ($other) {
                return (self::ATTRIBUTES[$key] ?? $key) . " {$attrs[$key]} already belongs to {$other}";
            }
        }

        return null;
    }

    public static function requiredOnDone(): bool
    {
        return (bool) Settings::get('production', 'serials.require_on_done', false);
    }

    public function normalize(string $serial): string
    {
        return strtoupper(trim(preg_replace('/\s+/', '', $serial) ?? ''));
    }

    /** Null = fine, otherwise the reason. */
    public function formatError(object $item, string $serial): ?string
    {
        $prefix = strtoupper((string) $item->serial_prefix);
        $digits = (int) $item->serial_digits;
        if ($prefix !== '' && ! str_starts_with($serial, $prefix)) {
            return "must start with {$prefix}";
        }
        if ($digits > 0) {
            $rest = substr($serial, strlen($prefix));
            if ($prefix === '') {
                if (! preg_match('/\d{' . $digits . '}$/', $serial)) {
                    return "must end with {$digits} digits";
                }
            } elseif (! preg_match('/^\d{' . $digits . '}$/', $rest)) {
                return "must be {$prefix} + {$digits} digits";
            }
        }
        if (strlen($serial) > 60) {
            return 'too long';
        }

        return null;
    }

    /** All numbers of a range, e.g. ...0001 to ...0050. @return list<string> */
    public function range(object $item, string $from, string $to): array
    {
        $from = $this->normalize($from);
        $to = $this->normalize($to);
        if (! preg_match('/^(.*?)(\d+)$/', $from, $a) || ! preg_match('/^(.*?)(\d+)$/', $to, $b)) {
            throw ValidationException::withMessages(['serials' => 'A range needs numbers ending with digits.']);
        }
        if ($a[1] !== $b[1] || strlen($a[2]) !== strlen($b[2])) {
            throw ValidationException::withMessages(['serials' => 'Both ends of the range must have the same model part and the same number of digits.']);
        }
        $start = (int) $a[2];
        $end = (int) $b[2];
        if ($end < $start) {
            [$start, $end] = [$end, $start];
        }
        if ($end - $start + 1 > self::MAX_BATCH) {
            throw ValidationException::withMessages(['serials' => 'At most ' . self::MAX_BATCH . ' numbers at once.']);
        }
        $width = strlen($a[2]);
        $out = [];
        for ($n = $start; $n <= $end; $n++) {
            $out[] = $a[1] . str_pad((string) $n, $width, '0', STR_PAD_LEFT);
        }

        return $out;
    }

    /** Next free number after the highest one of the product (only with prefix + digits). */
    public function next(object $item): ?string
    {
        $prefix = strtoupper((string) $item->serial_prefix);
        $digits = (int) $item->serial_digits;
        if ($prefix === '' || $digits <= 0) {
            return null;
        }
        $max = DB::table('prd_serials')->where('item_id', $item->id)
            ->whereRaw('upper(serial) LIKE ?', [addcslashes($prefix, '%_\\') . '%'])
            ->whereRaw('length(serial) = ?', [strlen($prefix) + $digits])
            ->max('serial');
        $n = $max ? (int) substr($max, strlen($prefix)) + 1 : 1;

        return $prefix . str_pad((string) $n, $digits, '0', STR_PAD_LEFT);
    }

    /**
     * Adds numbers to a work order. Numbers already on the same WO are updated (attributes), not duplicated.
     *
     * @param list<array{serial: string, attributes?: array<string, mixed>}> $rows
     * @return array{added: int, updated: int, errors: list<array{serial: string, error: string}>}
     */
    public function addToWo(object $wo, array $rows, string $source, ?int $userId, bool $allowOverQuantity = false): array
    {
        $item = DB::table('inv_items')->where('id', $wo->item_id)->first(['id', 'serial_tracking', 'serial_prefix', 'serial_digits', 'part_number', 'code']);
        $added = 0;
        $updated = 0;
        $errors = [];
        $limit = (float) $wo->quantity;
        $count = (int) DB::table('prd_serials')->where('wo_id', $wo->id)->count();
        $seen = [];

        foreach ($rows as $r) {
            $attrs = isset($r['attributes']) && is_array($r['attributes']) ? $this->normalizeAttributes($r['attributes']) : null;
            // the PID is the product's serial number
            $serial = $this->normalize((string) (($r['serial'] ?? '') !== '' ? $r['serial'] : ($attrs['pid'] ?? '')));
            if ($attrs !== null && isset($attrs['pid']) && $this->normalize($attrs['pid']) === $serial) {
                unset($attrs['pid']);
            }
            if ($serial === '') {
                continue;
            }
            if (isset($seen[$serial])) {
                $errors[] = ['serial' => $serial, 'error' => 'twice in this batch'];

                continue;
            }
            $seen[$serial] = true;

            $existing = DB::table('prd_serials')->whereRaw('upper(serial) = ?', [$serial])->first(['id', 'wo_id', 'item_id', 'attributes']);
            if ($existing) {
                if ((int) $existing->wo_id === (int) $wo->id) {
                    if ($attrs && ($dup = $this->duplicateAttribute($attrs, (int) $existing->id))) {
                        $errors[] = ['serial' => $serial, 'error' => $dup];

                        continue;
                    }
                    if ($attrs) {
                        $merged = array_merge(json_decode((string) $existing->attributes, true) ?: [], $attrs);
                        DB::table('prd_serials')->where('id', $existing->id)->update(['attributes' => json_encode($merged), 'updated_at' => now()]);
                        $updated++;
                    }

                    continue;
                }
                $where = DB::table('prd_work_orders')->where('id', $existing->wo_id)->value('number') ?? 'another product';
                $errors[] = ['serial' => $serial, 'error' => "already exists ({$where})"];

                continue;
            }
            if ($err = $this->formatError($item, $serial)) {
                $errors[] = ['serial' => $serial, 'error' => $err];

                continue;
            }
            if ($attrs && ($dup = $this->duplicateAttribute($attrs, null))) {
                $errors[] = ['serial' => $serial, 'error' => $dup];

                continue;
            }
            if (! $allowOverQuantity && $count >= $limit) {
                $errors[] = ['serial' => $serial, 'error' => 'more numbers than the WO quantity (' . rtrim(rtrim((string) $wo->quantity, '0'), '.') . ')'];

                continue;
            }
            DB::table('prd_serials')->insert([
                'serial' => $serial, 'item_id' => $item->id, 'wo_id' => $wo->id, 'source' => $source,
                'attributes' => json_encode($attrs ?: (object) []), 'created_by' => $userId,
            ]);
            $count++;
            $added++;
        }

        return ['added' => $added, 'updated' => $updated, 'errors' => $errors];
    }

    /** Does the WO have enough numbers to put $quantity more products into stock? */
    public function checkForCompletion(object $wo, float $quantity): void
    {
        if (! self::requiredOnDone() || $wo->serials_skipped) {
            return;
        }
        $tracked = (bool) DB::table('inv_items')->where('id', $wo->item_id)->value('serial_tracking');
        if (! $tracked) {
            return;
        }
        $have = (int) DB::table('prd_serials')->where('wo_id', $wo->id)->count();
        $need = (int) ceil((float) $wo->completed_quantity + $quantity - 1e-9);
        if ($have < $need) {
            throw ValidationException::withMessages(['quantity' => "Serial numbers missing: {$have} entered, {$need} needed for this quantity. Scan them first (or switch serial numbers off for this WO)."]);
        }
    }
}
