<?php

declare(strict_types=1);

namespace Modules\Inventory\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Modules\Inventory\Import\ImportRunner;

/**
 * Marks the day the new system goes live. After that "replace previous import"
 * and renumbering of codes are blocked; correction imports remain possible.
 */
final class GoLiveCommand extends Command
{
    protected $signature = 'erp:inventory-go-live {--force : Do not ask for confirmation}';

    protected $description = 'Mark Inventory as live (blocks replacing imports and renumbering)';

    public function handle(): int
    {
        if (ImportRunner::isLive()) {
            $at = DB::table('settings')->where('module_code', 'inventory')->where('key', 'go_live_at')->value('value');
            $this->info('Inventory is already live since ' . json_decode((string) $at) . '.');

            return self::SUCCESS;
        }
        if (! $this->option('force') && ! $this->confirm('After this, the previous import can no longer be replaced and codes cannot be renumbered. Continue?')) {
            return self::FAILURE;
        }

        DB::table('settings')->insert([
            'module_code' => 'inventory',
            'key' => 'go_live_at',
            'value' => json_encode(now()->toIso8601String()),
        ]);
        $this->info('Inventory is live.');

        return self::SUCCESS;
    }
}
