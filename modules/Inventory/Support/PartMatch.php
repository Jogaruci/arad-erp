<?php

declare(strict_types=1);

namespace Modules\Inventory\Support;

use Illuminate\Support\Facades\DB;
use Modules\Inventory\Import\LcscCart;

/**
 * Part numbers are not unique (different manufacturers use the same number); items are identified by the ARAD code.
 * Matching a file row (part number + manufacturer) with Inventory:
 *   - one item with this part number and no different manufacturer        → that item
 *   - several items: exactly one with the same manufacturer                → that item
 *   - otherwise                                                            → "choose" (the candidates are listed)
 */
final class PartMatch
{
    /**
     * Items by part number (lower, trimmed), with manufacturer and category.
     *
     * @param  list<string>  $partNumbers
     * @return array<string, list<object>>
     */
    public static function candidates(array $partNumbers): array
    {
        $keys = array_values(array_unique(array_filter(array_map(fn ($p) => mb_strtolower(trim((string) $p)), $partNumbers))));
        $out = [];
        foreach (array_chunk($keys, 500) as $chunk) {
            DB::table('inv_items as i')->leftJoin('inv_manufacturers as m', 'm.id', '=', 'i.manufacturer_id')
                ->leftJoin('inv_categories as c', 'c.id', '=', 'i.category_id')
                ->whereNull('i.deleted_at')->whereIn(DB::raw('lower(trim(i.part_number))'), $chunk)
                ->orderByRaw("i.status = 'active' DESC")->orderBy('i.code_number')
                ->get(['i.id', 'i.uuid', 'i.code', 'i.name', 'i.part_number', 'i.status', 'i.unit_code', 'i.manufacturer_id', 'm.name as manufacturer',
                    'c.name as category', DB::raw('lower(trim(i.part_number)) AS k')])
                ->each(function ($r) use (&$out): void {
                    $out[$r->k][] = $r;
                });
        }

        return $out;
    }

    /**
     * @param  list<object>  $found  candidates of one part number
     * @return array{item: ?object, choose: bool, why: string}
     */
    public static function resolve(array $found, ?string $manufacturer): array
    {
        $maker = trim((string) $manufacturer);
        if ($found === []) {
            return ['item' => null, 'choose' => false, 'why' => 'not found'];
        }
        $same = $maker === '' ? [] : array_values(array_filter($found, fn ($i) => $i->manufacturer !== null && self::sameMaker($i->manufacturer, $maker)));
        if (count($found) === 1) {
            $i = $found[0];
            // one item: it is the one, unless both manufacturers are known and differ
            if ($maker === '' || $i->manufacturer === null || $same !== []) {
                return ['item' => $i, 'choose' => false, 'why' => 'part number'];
            }

            return ['item' => null, 'choose' => true, 'why' => "same part number, other manufacturer ({$i->manufacturer})"];
        }
        if (count($same) === 1) {
            return ['item' => $same[0], 'choose' => false, 'why' => 'part number + manufacturer'];
        }

        return ['item' => null, 'choose' => true, 'why' => count($found) . ' items with this part number' . ($maker === '' ? ', no manufacturer in the file' : '')];
    }

    /** Same manufacturer, also for usual short / long names ("TI" = "Texas Instruments", "Vishay" = "Vishay Intertech"). */
    public static function sameMaker(string $a, string $b): bool
    {
        $norm = function (string $s): string {
            $s = mb_strtolower(trim($s));
            $full = LcscCart::fullMakerName($s);
            $s = mb_strtolower($full ?? $s);
            $s = (string) preg_replace('/\b(inc|ltd|llc|corp|corporation|co|gmbh|ag|limited|electronics?|semiconductors?|technolog(y|ies)|intertech(nology)?)\b/u', '', $s);

            return (string) preg_replace('/[^a-z0-9]+/u', '', $s);
        };
        $x = $norm($a);
        $y = $norm($b);
        if ($x === '' || $y === '') {
            return false;
        }

        return $x === $y || (strlen($x) >= 4 && str_starts_with($y, $x)) || (strlen($y) >= 4 && str_starts_with($x, $y));
    }

    /** A candidate for the screen. */
    public static function brief(object $i): array
    {
        return ['id' => (int) $i->id, 'uuid' => $i->uuid, 'code' => $i->code, 'name' => $i->name, 'part_number' => $i->part_number,
            'manufacturer' => $i->manufacturer, 'category' => $i->category, 'status' => $i->status, 'unit_code' => $i->unit_code ?? null];
    }

    /** Link two items as substitutes of each other (both ways); nothing when they are linked already. */
    public static function linkSubstitutes(int $a, int $b, string $note, ?int $userId = null): bool
    {
        if ($a === $b) {
            return false;
        }
        $exists = DB::table('inv_item_substitutes')->whereRaw('LEAST(item_id, substitute_id) = ? AND GREATEST(item_id, substitute_id) = ?', [min($a, $b), max($a, $b)])->exists();
        if ($exists) {
            return false;
        }
        DB::table('inv_item_substitutes')->insert(['item_id' => $a, 'substitute_id' => $b, 'direction' => 'both', 'note' => mb_substr($note, 0, 200), 'created_by' => $userId]);

        return true;
    }
}
