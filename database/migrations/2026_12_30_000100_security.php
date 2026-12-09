<?php

use App\Core\Database\SqlFileMigration;

return new class extends SqlFileMigration
{
    protected function upFile(): string
    {
        return database_path('sql/core/005_security_up.sql');
    }

    protected function downFile(): string
    {
        return database_path('sql/core/005_security_down.sql');
    }
};
