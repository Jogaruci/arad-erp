<?php

declare(strict_types=1);

namespace Modules\Inventory;

use App\Core\Modules\ModuleServiceProvider;
use Modules\Inventory\Console\GoLiveCommand;
use Modules\Inventory\Console\RenumberItemsCommand;

final class InventoryServiceProvider extends ModuleServiceProvider
{
    protected function modulePath(): string
    {
        return __DIR__;
    }

    public function boot(): void
    {
        parent::boot();

        if ($this->app->runningInConsole()) {
            $this->commands([RenumberItemsCommand::class, GoLiveCommand::class]);
        }
    }
}
