<?php

declare(strict_types=1);

namespace Modules\Links;

use App\Core\Modules\ModuleServiceProvider;

final class LinksServiceProvider extends ModuleServiceProvider
{
    protected function modulePath(): string
    {
        return __DIR__;
    }
}
