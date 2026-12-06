<?php

declare(strict_types=1);

namespace Modules\Finance;

use App\Core\Modules\ModuleServiceProvider;

final class FinanceServiceProvider extends ModuleServiceProvider
{
    protected function modulePath(): string
    {
        return __DIR__;
    }
}
