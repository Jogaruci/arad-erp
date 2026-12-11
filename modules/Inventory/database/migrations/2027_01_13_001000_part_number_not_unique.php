<?php

use App\Core\Database\SqlFileMigration;

return new class extends SqlFileMigration
{
    protected function upFile(): string
    {
        return dirname(__DIR__) . '/sql/010_part_number_not_unique_up.sql';
    }

    protected function downFile(): string
    {
        return dirname(__DIR__) . '/sql/010_part_number_not_unique_down.sql';
    }
};
