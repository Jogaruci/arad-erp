<?php

declare(strict_types=1);

namespace App\Core\Database;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Migration that runs a pair of SQL files (PostgreSQL).
 *
 * Schema is written in plain SQL on purpose: constraints, triggers, ltree,
 * trigram indexes and privileges are first-class there, and the files can be
 * reviewed and tested directly with psql.
 *
 * Must be run with the owner connection:
 *   php artisan migrate --database=pgsql_owner
 */
abstract class SqlFileMigration extends Migration
{
    abstract protected function upFile(): string;

    abstract protected function downFile(): string;

    public function up(): void
    {
        $this->runFile($this->upFile());
    }

    public function down(): void
    {
        $this->runFile($this->downFile());
    }

    protected function runFile(string $path): void
    {
        if (! is_file($path)) {
            throw new RuntimeException("SQL file not found: {$path}");
        }

        $connection = DB::connection($this->getConnection());
        if ($connection->getDriverName() !== 'pgsql') {
            throw new RuntimeException('ARAD ERP requires PostgreSQL.');
        }

        $appRole = (string) config('database.connections.pgsql.username');
        if (! preg_match('/^[a-z_][a-z0-9_]*$/', $appRole)) {
            throw new RuntimeException("Invalid application DB role name '{$appRole}'.");
        }
        if ($appRole === $connection->getConfig('username')) {
            throw new RuntimeException(
                'Migrations must run as the owner role: php artisan migrate --database=pgsql_owner'
            );
        }

        $sql = str_replace(
            ['{{app_role}}', '{{app_role_name}}'],
            ['"' . $appRole . '"', $appRole],
            (string) file_get_contents($path)
        );
        $connection->unprepared($sql);
    }
}
