<?php

declare(strict_types=1);

namespace Modules\Inventory;

use App\Core\Modules\ModuleServiceProvider;

final class InventoryServiceProvider extends ModuleServiceProvider
{
    protected function modulePath(): string
    {
        return __DIR__;
    }
}
