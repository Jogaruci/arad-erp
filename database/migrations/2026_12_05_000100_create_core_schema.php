<?php

use App\Core\Database\SqlFileMigration;

return new class extends SqlFileMigration
{
    protected function upFile(): string
    {
        return database_path('sql/core/001_core_up.sql');
    }

    protected function downFile(): string
    {
        return database_path('sql/core/001_core_down.sql');
    }
};
