<?php

declare(strict_types=1);

namespace App\Core\Modules;

use Illuminate\Support\ServiceProvider;

/**
 * Base class for every ERP module provider.
 *
 * A module lives in modules/<Name>/ and contains:
 *   module.php                 manifest (code, name, permissions, default roles, settings)
 *   database/migrations/       migrations (run as the owner DB role)
 *   database/sql/              SQL used by the migrations
 *   routes/web.php             (optional) module routes, prefixed with /<code>
 */
abstract class ModuleServiceProvider extends ServiceProvider
{
    /** Absolute path of the module directory. */
    abstract protected function modulePath(): string;

    public function register(): void
    {
        $manifest = require $this->modulePath() . '/module.php';
        $this->app->make(ModuleRegistry::class)->register($manifest, $this->modulePath());
    }

    public function boot(): void
    {
        $migrations = $this->modulePath() . '/database/migrations';
        if (is_dir($migrations)) {
            $this->loadMigrationsFrom($migrations);
        }

        $routes = $this->modulePath() . '/routes/web.php';
        if (is_file($routes) && ! $this->app->routesAreCached()) {
            $this->loadRoutesFrom($routes);
        }
    }
}
