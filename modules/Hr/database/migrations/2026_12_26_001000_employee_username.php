<?php

use App\Core\Database\SqlFileMigration;

return new class extends SqlFileMigration
{
    protected function upFile(): string
    {
        return dirname(__DIR__) . "/sql/002_employee_username_up.sql";
    }

    protected function downFile(): string
    {
        return dirname(__DIR__) . "/sql/002_employee_username_down.sql";
    }
};
