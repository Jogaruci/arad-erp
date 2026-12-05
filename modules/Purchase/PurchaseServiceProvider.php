<?php

declare(strict_types=1);

namespace Modules\Purchase;

use App\Core\Modules\ModuleServiceProvider;

final class PurchaseServiceProvider extends ModuleServiceProvider
{
    protected function modulePath(): string
    {
        return __DIR__;
    }
}
