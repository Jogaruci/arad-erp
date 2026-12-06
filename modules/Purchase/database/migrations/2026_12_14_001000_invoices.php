<?php

use App\Core\Database\SqlFileMigration;

return new class extends SqlFileMigration
{
    protected function upFile(): string
    {
        return dirname(__DIR__) . '/sql/005_invoices_up.sql';
    }

    protected function downFile(): string
    {
        return dirname(__DIR__) . '/sql/005_invoices_down.sql';
    }
};
