<?php

namespace Database\Seeders;

use App\Core\Modules\ModuleRegistry;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Modules\Inventory\Seeders\InventorySeeder;

/**
 * Starting data for a fresh installation. Idempotent (safe to run again):
 * existing settings and records are never overwritten.
 */
class ErpSeeder extends Seeder
{
    public function run(ModuleRegistry $registry): void
    {
        Artisan::call('erp:sync', [], $this->command?->getOutput());

        foreach (config('erp.currencies') as $i => $currency) {
            DB::table('currencies')->insertOrIgnore($currency + ['sort' => ($i + 1) * 10]);
        }

        $settings = [
            'core' => [
                'company_name' => config('erp.company_name'),
                'date_format' => config('erp.date_format'),
                'datetime_format' => config('erp.datetime_format'),
                'default_currency' => config('erp.default_currency'),
            ],
        ];
        foreach ($registry->all() as $code => $module) {
            foreach ($module['settings'] ?? [] as $key => $value) {
                $settings[$code][$key] = $value;
            }
        }

        foreach ($settings as $module => $values) {
            foreach ($values as $key => $value) {
                DB::table('settings')->insertOrIgnore([
                    'module_code' => $module,
                    'key' => $key,
                    'value' => json_encode($value, JSON_UNESCAPED_UNICODE),
                ]);
            }
        }

        $this->call(InventorySeeder::class);
    }
}
