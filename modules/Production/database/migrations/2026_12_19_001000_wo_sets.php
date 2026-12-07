<?php

use App\Core\Database\SqlFileMigration;

return new class extends SqlFileMigration
{
    protected function upFile(): string
    {
        return dirname(__DIR__) . '/sql/004_wo_sets_up.sql';
    }

    protected function downFile(): string
    {
        return dirname(__DIR__) . '/sql/004_wo_sets_down.sql';
    }
};
