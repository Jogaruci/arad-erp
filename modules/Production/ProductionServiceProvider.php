<?php

declare(strict_types=1);

namespace Modules\Production;

use App\Core\Modules\ModuleServiceProvider;

final class ProductionServiceProvider extends ModuleServiceProvider
{
    protected function modulePath(): string
    {
        return __DIR__;
    }
}
