<?php

declare(strict_types=1);

namespace Modules\Inventory\Import;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Modules\Inventory\Services\CategorySchema;
use Modules\Inventory\Support\SiValue;
use RuntimeException;
use Throwable;

/**
 * Runs an import batch (from a queued job):
 *  - initial:    creates items, attributes, stock and cost price from the old exports;
 *                "replace" first deletes ALL items and stock (allowed only before go-live)
 *  - correction: compares the stock file with the system by part number (then name)
 *                and corrects ONLY quantities with "adjustment" movements.
 */
final class ImportRunner
{
    /** Units of technical attributes, needed to read "10k", "100n" ... */
    private const ATTRIBUTE_UNITS = ['resistance' => 'Ω', 'capacitance' => 'F', 'inductance' => 'H', 'voltage' => 'V', 'power' => 'W', 'current' => 'A'];

    /** Tables emptied by "replace previous import" (child tables first). */
    private const ITEM_TABLES = [
        'inv_stock_counts', 'inv_item_search', 'inv_stock_movements', 'inv_stock_levels', 'inv_supplier_prices',
        'inv_item_suppliers', 'inv_item_files', 'inv_item_substitutes', 'inv_item_attribute_values', 'inv_items',
    ];

    public function __construct(private readonly CategorySchema $schemas)
    {
    }

    /**
     * Rows of the file whose part number has several items in Inventory (or one item of another manufacturer):
     * the user chooses in the import window. Part numbers are not unique – the ARAD code is.
     *   initial:    choose the existing item (= same item, not added) or "new" (added as a new item, substitute of the others)
     *   correction: choose the item whose quantity is corrected, or "skip"
     *
     * @param  list<array<string, mixed>>  $records
     * @return list<array<string, mixed>>
     */
    public static function matching(array $records, string $kind): array
    {
        $cands = \Modules\Inventory\Support\PartMatch::candidates(array_map(fn ($r) => (string) $r['part_number'], $records));
        $out = [];
        if ($kind === 'correction') {
            $out = self::similar($records, $cands);
        }
        foreach ($records as $i => $r) {
            $key = mb_strtolower(trim((string) $r['part_number']));
            if ($key === '' || ! isset($cands[$key])) {
                continue;
            }
            $maker = self::makerName($r['manufacturer'] ?? null);
            $res = \Modules\Inventory\Support\PartMatch::resolve($cands[$key], $maker);
            if (! $res['choose']) {
                continue;
            }
            $out[] = [
                'i' => $i, 'part_number' => $r['part_number'], 'name' => $r['name'], 'manufacturer' => $maker, 'quantity' => $r['quantity'] ?? null,
                'why' => $res['why'],
                'candidates' => array_map(fn ($c) => \Modules\Inventory\Support\PartMatch::brief($c), $cands[$key]),
                // a known, different manufacturer: a new item (substitute of the others); no manufacturer: the user must choose
                'default' => $kind === 'initial' && $maker !== null ? 'new' : null,
            ];
            if (count($out) >= 1000) {
                break;
            }
        }
        usort($out, fn ($a, $b) => $a['i'] <=> $b['i']);

        return $out;
    }

    /**
     * Correction: rows whose part number is not in ERP (and the name does not find one item either) –
     * items whose part number starts with the same 4 characters, the closest first (the end of a part number was often changed).
     *
     * @param  array<string, list<object>>  $cands  exact part-number candidates
     */
    private static function similar(array $records, array $cands): array
    {
        $byName = [];
        foreach (DB::table('inv_items')->whereNull('deleted_at')->get(['id', 'name']) as $item) {
            $byName[LegacyExport::nameKey($item->name)][] = $item->id;
        }
        $rows = [];
        foreach ($records as $i => $r) {
            $key = mb_strtolower(trim((string) $r['part_number']));
            if (mb_strlen($key) < 4 || isset($cands[$key]) || count($byName[LegacyExport::nameKey($r['raw_name'] ?? $r['name'])] ?? []) === 1) {
                continue;
            }
            $rows[$i] = $key;
        }
        if ($rows === []) {
            return [];
        }
        // items found exactly by another row of the file: still offered, but marked
        $inFile = [];
        foreach ($cands as $list) {
            foreach ($list as $c) {
                $inFile[(int) $c->id] = true;
            }
        }
        $byPrefix = [];
        $prefixes = array_values(array_unique(array_map(fn ($k) => mb_substr($k, 0, 4), $rows)));
        foreach (array_chunk($prefixes, 500) as $chunk) {
            DB::table('inv_items as i')->leftJoin('inv_manufacturers as m', 'm.id', '=', 'i.manufacturer_id')
                ->leftJoin('inv_categories as c', 'c.id', '=', 'i.category_id')
                ->whereNull('i.deleted_at')->whereNotNull('i.part_number')
                ->whereIn(DB::raw('left(lower(trim(i.part_number)), 4)'), $chunk)
                ->get(['i.id', 'i.uuid', 'i.code', 'i.name', 'i.part_number', 'i.status', 'i.unit_code', 'm.name as manufacturer', 'c.name as category',
                    DB::raw('left(lower(trim(i.part_number)), 4) AS p')])
                ->each(function ($c) use (&$byPrefix): void {
                    $byPrefix[$c->p][] = $c;
                });
        }
        $out = [];
        foreach ($rows as $i => $key) {
            $list = $byPrefix[mb_substr($key, 0, 4)] ?? [];
            if ($list === []) {
                continue;
            }
            // order: not matched by another row first, then the longest common beginning, then the smallest difference
            $score = function (object $c) use ($key, $inFile): array {
                $pn = mb_strtolower(trim((string) $c->part_number));
                $common = 0;
                $n = min(mb_strlen($pn), mb_strlen($key));
                while ($common < $n && mb_substr($pn, $common, 1) === mb_substr($key, $common, 1)) {
                    $common++;
                }

                return [isset($inFile[(int) $c->id]) ? 1 : 0, -$common, levenshtein(mb_substr($pn, 0, 255), mb_substr($key, 0, 255))];
            };
            usort($list, fn ($a, $b) => $score($a) <=> $score($b));
            $r = $records[$i];
            $out[] = [
                'i' => $i, 'part_number' => $r['part_number'], 'name' => $r['name'], 'manufacturer' => self::makerName($r['manufacturer'] ?? null),
                'quantity' => $r['quantity'] ?? null, 'similar' => true,
                'why' => 'not in ERP – items whose part number starts with “' . mb_strtoupper(mb_substr($key, 0, 4)) . '”',
                'candidates' => array_map(fn ($c) => \Modules\Inventory\Support\PartMatch::brief($c) + ['in_file' => isset($inFile[(int) $c->id])],
                    array_slice($list, 0, 30)),
                'default' => null,
            ];
            if (count($out) >= 1000) {
                break;
            }
        }

        return $out;
    }

    /** Our name of the manufacturer of an old-system row (legacy id), if known. */
    private static function makerName(?string $legacyId): ?string
    {
        static $cache = [];
        if ($legacyId === null || $legacyId === '') {
            return null;
        }

        return $cache[$legacyId] ??= DB::table('inv_manufacturer_legacy_ids as l')->join('inv_manufacturers as m', 'm.id', '=', 'l.manufacturer_id')
            ->where('l.legacy_id', $legacyId)->value('m.name');
    }

    public static function isLive(): bool
    {
        return DB::table('settings')->where('module_code', 'inventory')->where('key', 'go_live_at')->exists();
    }

    /** Reads the uploaded files of a batch. */
    public static function readBatch(object $batch): array
    {
        $files = json_decode((string) $batch->files, true) ?: [];
        $disk = Storage::disk('local');
        $products = isset($files['products']['path']) ? $disk->path($files['products']['path']) : null;
        $stock = isset($files['stock']['path']) ? $disk->path($files['stock']['path']) : null;

        return LegacyExport::load($products, $stock);
    }

    public function run(int $batchId): void
    {
        $batch = DB::table('inv_import_batches')->where('id', $batchId)->first();
        if ($batch === null || $batch->status === 'done') {
            return;
        }

        $this->progress($batchId, ['status' => 'running'], ['phase' => 'reading files', 'done' => 0]);
        DB::select("SELECT set_config('erp.user_id', ?, false)", [(string) ($batch->created_by ?? '')]);

        try {
            $result = $batch->kind === 'initial' ? $this->initial($batch) : $this->correction($batch);
            $this->progress($batchId, [
                'status' => 'done',
                'finished_at' => now(),
                'report' => json_encode($result['report'], JSON_UNESCAPED_UNICODE),
            ], $result['stats'] + ['phase' => 'finished']);
        } catch (Throwable $e) {
            $this->progress($batchId, ['status' => 'failed', 'finished_at' => now()], ['phase' => 'failed', 'error' => $e->getMessage()]);
            throw $e;
        }
    }

    // ------------------------------------------------------------------ initial import

    /** @return array{stats: array<string, mixed>, report: list<array<string, mixed>>} */
    private function initial(object $batch): array
    {
        $options = json_decode((string) $batch->options, true) ?: [];
        $mapping = json_decode((string) $batch->mapping, true) ?: [];
        $warehouseId = (int) ($options['warehouse_id'] ?? DB::table('inv_warehouses')->where('is_default', true)->value('id'));

        if (! empty($options['replace'])) {
            if (self::isLive()) {
                throw new RuntimeException('The system is live: replacing the previous import is no longer allowed.');
            }
            $this->progress((int) $batch->id, [], ['phase' => 'deleting previous items']);
            $this->wipeItems((int) $batch->id);
        }

        $data = self::readBatch($batch);
        $records = $data['records'];
        $total = count($records);
        $report = [];
        $stats = ['total' => $total, 'created' => 0, 'skipped_existing' => 0, 'with_stock' => 0, 'attributes' => 0, 'negative' => 0, 'unparsed_values' => 0];

        // Without "replace" the import only ADDS items that are not in Inventory yet; existing items stay untouched.
        // Part numbers are not unique: the same part number of another manufacturer is a new item, linked as a substitute
        // (the window asks when the manufacturer does not decide it – choices in the options).
        $choices = $options['choices'] ?? [];
        $defaults = [];
        foreach (json_decode((string) $batch->stats, true)['preview']['matches'] ?? [] as $m) {
            $defaults[$m['i']] = $m['default'];
        }
        $cands = empty($options['replace']) ? \Modules\Inventory\Support\PartMatch::candidates(array_map(fn ($r) => (string) $r['part_number'], $records)) : [];
        $existingName = [];
        if (empty($options['replace'])) {
            foreach (DB::table('inv_items')->whereNull('deleted_at')->whereRaw("COALESCE(trim(part_number), '') = ''")->pluck('name') as $n) {
                $existingName[mb_strtolower(trim($n))] = true;
            }
        }
        $stats['substitutes'] = 0;

        DB::transaction(function () use ($batch, $records, $mapping, $warehouseId, $total, $choices, $defaults, $cands, &$report, &$stats, &$existingName): void {
            $categoryIds = CategoryMapper::resolve($mapping);
            $lookups = new ImportLookups();
            $userId = $batch->created_by;
            $skipped = [];
            $linkTo = [];
            $made = [];        // part number => items added by this import

            foreach ($records as $i => $r) {
                $pnKey = mb_strtolower(trim((string) $r['part_number']));
                $linkTo = [];
                if ($pnKey !== '') {
                    $found = $cands[$pnKey] ?? [];
                    $res = \Modules\Inventory\Support\PartMatch::resolve($found, self::makerName($r['manufacturer'] ?? null));
                    $exists = $res['item'] !== null;
                    if ($res['choose']) {
                        $choice = $choices[$i] ?? $choices[(string) $i] ?? $defaults[$i] ?? null;
                        if ($choice === null) {
                            throw new RuntimeException("Choose the item for part number {$r['part_number']} (row " . ($i + 1) . ').');
                        }
                        $exists = $choice !== 'new';               // an existing item (or skip) = not added
                        $linkTo = $choice === 'new' ? array_map(fn ($c) => (int) $c->id, $found) : [];
                    }
                    // twice in the file with the same (or an unknown) manufacturer: added once
                    $maker = self::makerName($r['manufacturer'] ?? null);
                    foreach ($made[$pnKey] ?? [] as $m) {
                        if ($maker === null || $m['maker'] === null || \Modules\Inventory\Support\PartMatch::sameMaker($m['maker'], $maker)) {
                            $exists = true;
                        }
                    }
                } else {
                    $exists = isset($existingName[mb_strtolower(trim($r['name']))]);
                }
                if ($exists) {
                    $stats['skipped_existing']++;
                    if (count($skipped) < 200) {
                        $skipped[] = ($r['part_number'] ?: $r['name']);
                    }
                    continue;
                }
                if ($pnKey === '') {
                    $existingName[mb_strtolower(trim($r['name']))] = true;
                }

                $legacy = $r['legacy_category'] ?? CategoryMapper::NONE;
                $categoryId = $categoryIds[$legacy] ?? $categoryIds[CategoryMapper::NONE] ?? null;
                if ($categoryId === null) {
                    throw new RuntimeException("No category chosen for \"{$legacy}\".");
                }

                $itemId = DB::table('inv_items')->insertGetId([
                    'category_id' => $categoryId,
                    'name' => mb_substr($r['name'], 0, 255),
                    'name_is_auto' => false,
                    'description' => $r['description'],
                    'part_number' => $r['part_number'] !== '' ? mb_substr($r['part_number'], 0, 100) : null,
                    'manufacturer_id' => $lookups->manufacturer($r['manufacturer']),
                    'package_id' => $lookups->package($r['package']),
                    'mounting_type_id' => $lookups->mounting($r['mounting']),
                    'packing_type_id' => $lookups->packing($r['packing']),
                    'pack_quantity' => $r['pack_quantity'],
                    'unit_code' => $r['unit'],
                    'rohs' => $r['rohs'],
                    'status' => $r['inactive'] ? 'inactive' : 'active',
                    'min_stock' => max(0, $r['min_stock']),
                    'hs_code' => $r['hs_code'],
                    'is_assembly' => $r['is_assembly'],
                    'cost_price' => $r['cost'],
                    'cost_currency' => $r['cost'] !== null ? 'INR' : null,
                    'cost_updated_at' => $r['cost'] !== null ? now() : null,
                    'cost_status' => $r['cost'] !== null ? 'unverified' : null,   // imported prices wait for approval (Finance)
                    'import_batch_id' => $batch->id,
                    'created_by' => $userId,
                    'updated_by' => $userId,
                ]);
                $stats['created']++;
                if ($pnKey !== '') {
                    // the same part number of another manufacturer: substitutes of each other
                    foreach ($linkTo as $other) {
                        $stats['substitutes'] += \Modules\Inventory\Support\PartMatch::linkSubstitutes($itemId, $other, 'Same part number (import)', $userId ? (int) $userId : null) ? 1 : 0;
                    }
                    // the same part number earlier in this file (another manufacturer): substitutes too
                    foreach ($made[$pnKey] ?? [] as $m) {
                        $stats['substitutes'] += \Modules\Inventory\Support\PartMatch::linkSubstitutes($itemId, $m['id'], 'Same part number (import)', $userId ? (int) $userId : null) ? 1 : 0;
                    }
                    $made[$pnKey][] = ['id' => $itemId, 'maker' => self::makerName($r['manufacturer'] ?? null)];
                }

                // technical attributes read from the name
                foreach ($r['attributes'] as $code => $text) {
                    $attr = $lookups->attribute($code);
                    if ($attr === null) {
                        continue;
                    }
                    $row = $this->attributeRow($attr, (string) $text);
                    if ($row === null) {
                        $stats['unparsed_values']++;
                        continue;
                    }
                    $this->ensureAssignment($categoryId, $attr, $lookups);
                    DB::table('inv_item_attribute_values')->insert(['item_id' => $itemId, 'attribute_id' => $attr->id] + $row);
                    $stats['attributes']++;
                }

                // stock on the day of the import
                $qty = $r['quantity'];
                if ($qty < 0) {
                    $stats['negative']++;
                    $report[] = ['type' => 'negative', 'part_number' => $r['part_number'], 'name' => $r['name'], 'quantity' => $qty];
                } elseif ($qty > 0) {
                    DB::table('inv_stock_movements')->insert([
                        'item_id' => $itemId,
                        'warehouse_id' => $warehouseId,
                        'quantity' => $qty,
                        'movement_type' => 'initial',
                        'reference_type' => 'import',
                        'reference_id' => $batch->id,
                        'note' => 'Stock from the old system',
                        'user_id' => $userId,
                    ]);
                    $stats['with_stock']++;
                }

                if ($i % 200 === 0) {
                    $this->progress((int) $batch->id, [], ['phase' => 'importing', 'done' => $i, 'total' => $total]);
                }
            }

            if ($skipped !== []) {
                $report[] = ['type' => 'skipped_existing', 'count' => $stats['skipped_existing'], 'names' => $skipped];
            }
            foreach ($lookups->created() as $kind => $names) {
                if ($names !== []) {
                    $report[] = ['type' => 'created_' . $kind, 'count' => count($names), 'names' => array_slice($names, 0, 200)];
                }
            }
        });

        return ['stats' => $stats, 'report' => $report];
    }

    // ------------------------------------------------------------------ correction import

    /** @return array{stats: array<string, mixed>, report: list<array<string, mixed>>} */
    private function correction(object $batch): array
    {
        $options = json_decode((string) $batch->options, true) ?: [];
        $warehouseId = (int) ($options['warehouse_id'] ?? DB::table('inv_warehouses')->where('is_default', true)->value('id'));
        $records = self::readBatch($batch)['records'];
        if ($records === []) {
            return ['stats' => ['total' => 0], 'report' => []];
        }

        // part numbers are not unique: several items → the manufacturer decides, else the choice made in the window
        $cands = \Modules\Inventory\Support\PartMatch::candidates(array_map(fn ($r) => (string) $r['part_number'], $records));
        $choices = $options['choices'] ?? [];
        $byName = [];
        foreach (DB::table('inv_items')->whereNull('deleted_at')->get(['id', 'code', 'name', 'part_number']) as $item) {
            $byName[LegacyExport::nameKey($item->name)][] = $item;
        }

        $stats = ['total' => count($records), 'updated' => 0, 'unchanged' => 0, 'not_found' => 0, 'skipped' => 0, 'duplicate' => 0, 'missing_in_file' => 0];
        $report = [];
        $seen = [];

        DB::transaction(function () use ($batch, $records, $cands, $choices, $byName, $warehouseId, &$stats, &$report, &$seen): void {
            foreach ($records as $i => $r) {
                $item = null;
                $found = $r['part_number'] !== '' ? ($cands[mb_strtolower(trim($r['part_number']))] ?? []) : [];
                if ($found !== []) {
                    $res = \Modules\Inventory\Support\PartMatch::resolve($found, self::makerName($r['manufacturer'] ?? null));
                    $item = $res['item'];
                    if ($res['choose']) {
                        $choice = $choices[$i] ?? $choices[(string) $i] ?? null;
                        if ($choice === null) {
                            throw new RuntimeException("Choose the item for part number {$r['part_number']} (row " . ($i + 1) . ').');
                        }
                        if ($choice === 'skip') {
                            $stats['skipped']++;
                            $report[] = ['type' => 'skipped', 'part_number' => $r['part_number'], 'name' => $r['name'], 'quantity' => $r['quantity']];

                            continue;
                        }
                        foreach ($found as $f) {
                            if ($f->uuid === $choice) {
                                $item = $f;
                            }
                        }
                    }
                }
                if ($item === null && $found === []) {
                    $candidates = $byName[LegacyExport::nameKey($r['raw_name'])] ?? [];
                    $item = count($candidates) === 1 ? $candidates[0] : null;
                    // not in ERP by part number / name: the item chosen in the window (similar part number) or skipped
                    $choice = $item === null ? ($choices[$i] ?? $choices[(string) $i] ?? null) : null;
                    if ($choice === 'skip') {
                        $stats['skipped']++;
                        $report[] = ['type' => 'skipped', 'part_number' => $r['part_number'], 'name' => $r['name'], 'quantity' => $r['quantity']];

                        continue;
                    }
                    if (is_string($choice) && $choice !== '') {
                        $item = DB::table('inv_items')->whereNull('deleted_at')->where('uuid', $choice)->first(['id', 'code', 'name', 'part_number']);
                    }
                }
                if ($item === null) {
                    $stats['not_found']++;
                    $report[] = ['type' => 'not_found', 'part_number' => $r['part_number'], 'name' => $r['name'], 'quantity' => $r['quantity']];
                    continue;
                }
                if (isset($seen[$item->id])) {
                    // the same item twice (e.g. chosen for a similar part number): the first row is used
                    $stats['duplicate']++;
                    $report[] = ['type' => 'duplicate', 'code' => $item->code, 'part_number' => $r['part_number'], 'name' => $r['name'], 'quantity' => $r['quantity']];

                    continue;
                }
                $seen[$item->id] = true;

                $target = max(0.0, (float) $r['quantity']);
                $current = (float) DB::table('inv_stock_levels')->where('item_id', $item->id)->where('warehouse_id', $warehouseId)->sum('quantity');
                $diff = round($target - $current, 4);
                if (abs($diff) < 0.00005) {
                    $stats['unchanged']++;
                    continue;
                }

                DB::table('inv_stock_movements')->insert([
                    'item_id' => $item->id,
                    'warehouse_id' => $warehouseId,
                    'quantity' => $diff,
                    'movement_type' => 'adjustment',
                    'reference_type' => 'import',
                    'reference_id' => $batch->id,
                    'note' => "Correction import: {$current} -> {$target}",
                    'user_id' => $batch->created_by,
                ]);
                $stats['updated']++;

                if ($i % 200 === 0) {
                    $this->progress((int) $batch->id, [], ['phase' => 'correcting', 'done' => $i, 'total' => count($records)]);
                }
            }
        });

        // items of the system that are not in the file
        $missing = DB::table('inv_items')->whereNull('deleted_at')->where('status', 'active')
            ->whereNotIn('id', array_keys($seen) ?: [0])->orderBy('code_number')->get(['code', 'name', 'part_number']);
        $stats['missing_in_file'] = $missing->count();
        foreach ($missing->take(500) as $m) {
            $report[] = ['type' => 'missing_in_file', 'code' => $m->code, 'part_number' => $m->part_number, 'name' => $m->name];
        }

        return ['stats' => $stats, 'report' => $report];
    }

    // ------------------------------------------------------------------ helpers

    /** @return array<string, mixed>|null */
    private function attributeRow(object $attr, string $text): ?array
    {
        $row = ['value_text' => $text, 'value_num' => null, 'value_bool' => null, 'value_date' => null, 'option_id' => null];

        if ($attr->data_type === 'quantity') {
            $num = SiValue::tryParse($text, self::ATTRIBUTE_UNITS[$attr->code] ?? $attr->unit);
            if ($num === null) {
                return null;
            }
            $row['value_num'] = $num;
        } elseif (in_array($attr->data_type, ['decimal', 'integer'], true)) {
            if (! is_numeric($text)) {
                return null;
            }
            $row['value_num'] = $text;
        } elseif ($attr->data_type === 'option') {
            $option = DB::table('inv_attribute_options')->where('attribute_id', $attr->id)
                ->whereRaw('lower(value) = lower(?)', [$text])->value('id');
            if ($option === null) {
                return null;
            }
            $row['option_id'] = $option;
        }

        return $row;
    }

    /** Makes sure the attribute is assigned to the category (directly or inherited). */
    private function ensureAssignment(int $categoryId, object $attr, ImportLookups $lookups): void
    {
        $assigned = $lookups->assignedAttributes($categoryId, fn () => array_map(
            fn ($a) => (int) $a['id'],
            $this->schemas->for($categoryId)['attributes']
        ));

        if (! in_array((int) $attr->id, $assigned, true)) {
            DB::table('inv_attribute_assignments')->insertOrIgnore([
                'category_id' => $categoryId,
                'attribute_id' => $attr->id,
                'is_filter' => true,
                'sort' => 100,
            ]);
            $lookups->addAssigned($categoryId, (int) $attr->id);
        }
    }

    /** Deletes all items and their stock (before go-live only). Runs as the owner role. */
    private function wipeItems(int $batchId): void
    {
        $owner = DB::connection(config('erp.owner_connection', 'pgsql_owner'));
        $owner->transaction(function () use ($owner, $batchId): void {
            $count = (int) $owner->table('inv_items')->count();
            $owner->statement('TRUNCATE ' . implode(', ', self::ITEM_TABLES) . ' RESTART IDENTITY');
            $owner->statement('ALTER SEQUENCE inv_item_code_seq RESTART WITH 1');
            $owner->table('audit_log')->insert([
                'user_id' => DB::table('inv_import_batches')->where('id', $batchId)->value('created_by'),
                'table_name' => 'inv_items',
                'action' => 'D',
                'old_data' => json_encode(['deleted_items' => $count, 'reason' => "replace previous import (batch {$batchId})"]),
            ]);
        });
    }

    /**
     * Writes status/progress through the owner connection, so it is visible
     * while the import transaction is still running.
     *
     * @param array<string, mixed> $fields
     * @param array<string, mixed> $stats
     */
    private function progress(int $batchId, array $fields, array $stats): void
    {
        $owner = DB::connection(config('erp.owner_connection', 'pgsql_owner'));
        $current = json_decode((string) $owner->table('inv_import_batches')->where('id', $batchId)->value('stats'), true) ?: [];
        $owner->table('inv_import_batches')->where('id', $batchId)->update($fields + [
            'stats' => json_encode(array_merge($current, $stats), JSON_UNESCAPED_UNICODE),
        ]);
    }
}
