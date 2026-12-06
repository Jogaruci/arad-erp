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
            $serial = $this->normalize((string) ($r['serial'] ?? ''));
            if ($serial === '') {
                continue;
            }
            if (isset($seen[$serial])) {
                $errors[] = ['serial' => $serial, 'error' => 'twice in this batch'];

                continue;
            }
            $seen[$serial] = true;
            $attrs = isset($r['attributes']) && is_array($r['attributes']) ? $r['attributes'] : null;

            $existing = DB::table('prd_serials')->whereRaw('upper(serial) = ?', [$serial])->first(['id', 'wo_id', 'item_id', 'attributes']);
            if ($existing) {
                if ((int) $existing->wo_id === (int) $wo->id) {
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
