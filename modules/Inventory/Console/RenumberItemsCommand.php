<?php

declare(strict_types=1);

namespace Modules\Inventory\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Modules\Inventory\Import\ImportRunner;

/**
 * One-time renumbering of item codes before go-live: closes the gaps left by
 * deleted test items, keeping the current order (ARAD-00000001, 00000002, ...).
 * Items in use come first; archived (deleted) items get the numbers after them.
 * Refused after go-live, because codes are then printed on labels.
 */
final class RenumberItemsCommand extends Command
{
    protected $signature = 'erp:inventory-renumber {--force : Do not ask for confirmation}';

    protected $description = 'Renumber item codes without gaps (only before go-live)';

    public function handle(): int
    {
        if (ImportRunner::isLive()) {
            $this->error('The system is live (erp:inventory-go-live was run). Codes can no longer be renumbered.');

            return self::FAILURE;
        }

        $owner = DB::connection(config('erp.owner_connection', 'pgsql_owner'));
        $count = (int) $owner->table('inv_items')->count();
        $prefix = strtoupper((string) (json_decode((string) $owner->table('settings')->where('module_code', 'inventory')->where('key', 'item_code.prefix')->value('value')) ?? 'ARAD'));
        $digits = (int) (json_decode((string) $owner->table('settings')->where('module_code', 'inventory')->where('key', 'item_code.digits')->value('value')) ?? 8);

        $this->info("{$count} items will get codes {$prefix}-" . str_pad('1', $digits, '0', STR_PAD_LEFT) . " … {$prefix}-" . str_pad((string) $count, $digits, '0', STR_PAD_LEFT) . ', in the current order (archived items at the end).');
        if (! $this->option('force') && ! $this->confirm('Continue?')) {
            return self::FAILURE;
        }

        $owner->transaction(function () use ($owner, $prefix, $digits): void {
            $owner->statement("SELECT set_config('erp.allow_code_change', 'on', true)");
            // step 1: temporary numbers far above the range, so the unique keys never collide
            $owner->statement(
                "UPDATE inv_items SET code_number = 900000000 + code_number, code = ? || '-' || (900000000 + code_number)::text",
                [$prefix]
            );
            // step 2: final numbers in the previous order
            $owner->statement(
                "WITH ordered AS (SELECT id, row_number() OVER (ORDER BY (deleted_at IS NOT NULL), code_number) AS rn FROM inv_items)
                 UPDATE inv_items i SET code_number = o.rn, code = ? || '-' || lpad(o.rn::text, ?, '0')
                   FROM ordered o WHERE o.id = i.id",
                [$prefix, $digits]
            );
            $max = (int) $owner->table('inv_items')->max('code_number');
            if ($max > 0) {
                $owner->statement('SELECT setval(\'inv_item_code_seq\', ?, true)', [$max]);
            } else {
                $owner->statement('ALTER SEQUENCE inv_item_code_seq RESTART WITH 1');
            }
        });

        $this->info('Done. Next new item: ' . $prefix . '-' . str_pad((string) ($count + 1), $digits, '0', STR_PAD_LEFT));

        return self::SUCCESS;
    }
}
