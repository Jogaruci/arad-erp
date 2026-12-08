<?php

declare(strict_types=1);

namespace App\Core\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Before going live: removes the test documents and keeps the master data.
 *
 * Removed: work orders (lines, events, files, serial numbers), sales orders, delivery notes, customer returns,
 *          purchase requests, RFQs, POs, receipt notes, returns to vendors, vendor invoices (lines, payments, files),
 *          stock movements and stock counts, their audit log entries; document numbering starts again at 0001.
 * Kept:    items, categories, attributes, dictionaries, photos, BOMs (revisions, files), substitutes, vendors, contacts,
 *          catalogue numbers and supplier price history, item prices (Finance), BOM costings and calculations,
 *          customers and sales prices, users, roles, settings, company, currency rates, API tokens.
 * Stock:   the current quantities stay - as one "initial" movement per item / warehouse / location ("opening stock").
 *
 * Without --force it only shows what would be removed. Make a backup first (scripts/backup.sh).
 */
final class ClearTestDataCommand extends Command
{
    protected $signature = 'erp:clear-test-data {--force : really remove (otherwise only shows the numbers)}';

    protected $description = 'Remove test documents (WO, SO, PR, RFQ, PO, RN, invoices, stock history) before going live; keep master data and current stock';

    /** in deleting order (children first) */
    private const TABLES = [
        'sal_delivery_serials', 'sal_return_lines', 'sal_returns', 'prd_serials', 'sal_delivery_lines', 'sal_deliveries', 'sal_orders',
        'prd_aster_log', 'prd_wo_files', 'prd_wo_events', 'prd_wo_lines', 'prd_work_orders',
        'pur_invoice_files', 'pur_invoice_payments', 'pur_invoice_lines', 'pur_invoices',
        'pur_return_lines', 'pur_returns', 'pur_receipt_lines', 'pur_receipts',
        'pur_po_events', 'pur_po_lines', 'pur_pos', 'pur_rfq_lines', 'pur_rfqs', 'pur_requests',
        'inv_stock_counts', 'inv_stock_movements', 'inv_stock_levels',
    ];

    /** documents whose numbering starts again */
    private const NUMBERS = ['PR', 'RFQ', 'PO', 'RN', 'RET', 'VI', 'WO', 'SO', 'DN', 'RMA'];

    public function handle(): int
    {
        $db = DB::connection((string) config('erp.owner_connection', 'pgsql_owner'));   // the owner may switch the protection triggers off
        $tables = array_values(array_filter(self::TABLES, fn ($t) => $db->getSchemaBuilder()->hasTable($t)));

        $this->info('Will be removed:');
        $rows = [];
        foreach ($tables as $t) {
            $rows[] = [$t, $db->table($t)->count()];
        }
        $this->table(['table', 'rows'], $rows);
        $opening = $db->table('inv_stock_levels')->where('quantity', '<>', 0)->count();
        $this->line("Current stock is kept as {$opening} opening stock entries (movement \"initial\").");
        $this->line('Kept: items, BOMs, vendors, catalogue numbers, prices, costings, customers, sales prices, users, roles, settings.');

        if (! $this->option('force')) {
            $this->warn('Nothing removed. Make a backup (bash scripts/backup.sh), then run again with --force.');

            return self::SUCCESS;
        }
        $name = (string) config('app.name');
        if ($this->input->isInteractive() && $this->ask("Type CLEAR to remove the test documents of {$name}") !== 'CLEAR') {
            $this->error('Stopped – nothing removed.');

            return self::FAILURE;
        }

        // attachment files of the removed documents (deleted from the disk after the database commit)
        $fileIds = [];
        foreach (['prd_wo_files', 'pur_invoice_files'] as $t) {
            if (in_array($t, $tables, true)) {
                $fileIds = array_merge($fileIds, $db->table($t)->pluck('file_id')->all());
            }
        }
        $files = $fileIds ? $db->table('files')->whereIn('id', $fileIds)->get(['id', 'disk', 'path'])->all() : [];

        $db->transaction(function () use ($db, $tables, $fileIds): void {
            $db->statement('CREATE TEMP TABLE erp_opening ON COMMIT DROP AS
                SELECT item_id, warehouse_id, location_id, quantity FROM inv_stock_levels WHERE quantity <> 0');
            // append-only / audit triggers off for the clean-up only
            foreach ([...$tables, 'audit_log'] as $t) {
                $db->statement("ALTER TABLE {$t} DISABLE TRIGGER USER");
            }
            foreach ($tables as $t) {
                $db->table($t)->delete();
            }
            if ($fileIds) {
                $db->table('files')->whereIn('id', $fileIds)->delete();
            }
            $db->table('audit_log')->whereIn('table_name', $tables)->delete();
            foreach ([...$tables, 'audit_log'] as $t) {
                $db->statement("ALTER TABLE {$t} ENABLE TRIGGER USER");
            }

            // opening stock = the quantities before the clean-up (the movement trigger fills inv_stock_levels again)
            $db->statement("INSERT INTO inv_stock_movements (item_id, warehouse_id, location_id, quantity, movement_type, reference_type, note)
                SELECT item_id, warehouse_id, location_id, quantity, CASE WHEN quantity > 0 THEN 'initial' ELSE 'adjustment' END,
                       'manual', 'Opening stock (go-live)'
                  FROM erp_opening");

            $db->table('doc_sequences')->whereIn('code', self::NUMBERS)->delete();   // numbering from 0001
            $now = now();
            $db->table('settings')->upsert([
                ['module_code' => 'core', 'key' => 'test_data_cleared_at', 'value' => json_encode($now->toIso8601String()), 'updated_at' => $now],
            ], ['module_code', 'key'], ['value', 'updated_at']);
            // after go-live the inventory import can no longer replace / renumber items
            if (! $db->table('settings')->where('module_code', 'inventory')->where('key', 'go_live_at')->exists()) {
                $db->table('settings')->insert(['module_code' => 'inventory', 'key' => 'go_live_at', 'value' => json_encode($now->toIso8601String())]);
            }
        });

        foreach ($files as $f) {
            Storage::disk($f->disk)->delete($f->path);
        }
        $after = $db->table('inv_stock_levels')->where('quantity', '<>', 0)->count();
        $this->info("Done. Opening stock entries: {$after}. Removed attachment files: " . count($files) . '.');

        return self::SUCCESS;
    }
}
