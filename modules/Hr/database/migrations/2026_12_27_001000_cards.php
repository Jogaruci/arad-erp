<?php

use App\Core\Database\SqlFileMigration;

return new class extends SqlFileMigration
{
    protected function upFile(): string
    {
        return dirname(__DIR__) . "/sql/003_cards_up.sql";
    }

    protected function downFile(): string
    {
        return dirname(__DIR__) . "/sql/003_cards_down.sql";
    }
};
