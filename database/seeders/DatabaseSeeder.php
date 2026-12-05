<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

/**
 * Replaces the starter kit's seeder (which creates a test user).
 * Users are created with: php artisan erp:create-admin <email> "<name>"
 */
class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->call(ErpSeeder::class);
    }
}
