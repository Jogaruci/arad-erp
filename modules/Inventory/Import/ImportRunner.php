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

        // Without "replace" the import only ADDS items that are not in Inventory yet
        // (same part number, or same name when there is no part number); existing items stay untouched.
        $existingPn = [];
        $existingName = [];
        foreach (DB::table('inv_items')->whereNull('deleted_at')->get(['part_number', 'name']) as $it) {
            if ($it->part_number !== null && trim($it->part_number) !== '') {
                $existingPn[mb_strtolower(trim($it->part_number))] = true;
            } else {
                $existingName[mb_strtolower(trim($it->name))] = true;
            }
        }

        DB::transaction(function () use ($batch, $records, $mapping, $warehouseId, $total, &$report, &$stats, &$existingPn, &$existingName): void {
            $categoryIds = CategoryMapper::resolve($mapping);
            $lookups = new ImportLookups();
            $userId = $batch->created_by;
            $skipped = [];

            foreach ($records as $i => $r) {
                $pnKey = mb_strtolower(trim((string) $r['part_number']));
                $exists = $pnKey !== '' ? isset($existingPn[$pnKey]) : isset($existingName[mb_strtolower(trim($r['name']))]);
                if ($exists) {
                    $stats['skipped_existing']++;
                    if (count($skipped) < 200) {
                        $skipped[] = ($r['part_number'] ?: $r['name']);
                    }
                    continue;
                }
                $pnKey !== '' ? $existingPn[$pnKey] = true : $existingName[mb_strtolower(trim($r['name']))] = true;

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

        $byPn = [];
        $byName = [];
        foreach (DB::table('inv_items')->whereNull('deleted_at')->get(['id', 'code', 'name', 'part_number']) as $item) {
            if ($item->part_number) {
                $byPn[mb_strtolower($item->part_number)] = $item;
            }
            $byName[LegacyExport::nameKey($item->name)][] = $item;
        }

        $stats = ['total' => count($records), 'updated' => 0, 'unchanged' => 0, 'not_found' => 0, 'missing_in_file' => 0];
        $report = [];
        $seen = [];

        DB::transaction(function () use ($batch, $records, $byPn, $byName, $warehouseId, &$stats, &$report, &$seen): void {
            foreach ($records as $i => $r) {
                $item = $r['part_number'] !== '' ? ($byPn[mb_strtolower($r['part_number'])] ?? null) : null;
                if ($item === null) {
                    $candidates = $byName[LegacyExport::nameKey($r['raw_name'])] ?? [];
                    $item = count($candidates) === 1 ? $candidates[0] : null;
                }
                if ($item === null) {
                    $stats['not_found']++;
                    $report[] = ['type' => 'not_found', 'part_number' => $r['part_number'], 'name' => $r['name'], 'quantity' => $r['quantity']];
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
