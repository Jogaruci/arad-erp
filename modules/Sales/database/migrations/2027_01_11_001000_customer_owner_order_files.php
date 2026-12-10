<?php

use App\Core\Database\SqlFileMigration;

return new class extends SqlFileMigration
{
    protected function upFile(): string
    {
        return dirname(__DIR__) . '/sql/010_customer_owner_order_files_up.sql';
    }

    protected function downFile(): string
    {
        return dirname(__DIR__) . '/sql/010_customer_owner_order_files_down.sql';
    }
};
