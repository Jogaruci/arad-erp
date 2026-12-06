<?php

declare(strict_types=1);

namespace Modules\Sales;

use App\Core\Modules\ModuleServiceProvider;

final class SalesServiceProvider extends ModuleServiceProvider
{
    protected function modulePath(): string
    {
        return __DIR__;
    }
}
