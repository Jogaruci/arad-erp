<?php

declare(strict_types=1);

namespace Modules\Rnd;

use App\Core\Modules\ModuleServiceProvider;

final class RndServiceProvider extends ModuleServiceProvider
{
    protected function modulePath(): string
    {
        return __DIR__;
    }
}
