<?php

use App\Core\Database\SqlFileMigration;

return new class extends SqlFileMigration
{
    protected function upFile(): string
    {
        return dirname(__DIR__) . '/sql/001_purchase_up.sql';
    }

    protected function downFile(): string
    {
        return dirname(__DIR__) . '/sql/001_purchase_down.sql';
    }
};
