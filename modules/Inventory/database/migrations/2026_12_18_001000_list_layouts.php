<?php

use App\Core\Database\SqlFileMigration;

return new class extends SqlFileMigration
{
    protected function upFile(): string
    {
        return dirname(__DIR__) . '/sql/009_list_layouts_up.sql';
    }

    protected function downFile(): string
    {
        return dirname(__DIR__) . '/sql/009_list_layouts_down.sql';
    }
};
