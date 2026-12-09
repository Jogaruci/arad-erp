<?php

declare(strict_types=1);

namespace App\Core;

use App\Core\Console\CreateSuperAdminCommand;
use App\Core\Console\SyncModulesCommand;
use App\Core\Http\Middleware\BlockPublicRegistration;
use App\Core\Http\Middleware\SetDatabaseActor;
use App\Core\Modules\ModuleRegistry;
use App\Core\Permissions\PermissionService;
use Illuminate\Auth\Events\Login;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

final class CoreServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(ModuleRegistry::class);
        $this->app->scoped(PermissionService::class);

        // Core registers itself like any other module.
        $this->app->make(ModuleRegistry::class)->register(require __DIR__ . '/module.php', __DIR__);

        // Owner connection (DDL) = app connection with other credentials.
        // When the configuration is cached (php artisan optimize), env() returns null,
        // but the cache already contains this connection: never overwrite it then.
        if (! $this->app->configurationIsCached() || ! config('database.connections.pgsql_owner.password')) {
            $base = config('database.connections.pgsql', []);
            config(['database.connections.pgsql_owner' => array_merge($base, [
                'username' => env('DB_OWNER_USERNAME', config('database.connections.pgsql_owner.username')),
                'password' => env('DB_OWNER_PASSWORD', config('database.connections.pgsql_owner.password')),
            ])]);
        }

        foreach (config('erp.modules', []) as $provider) {
            $this->app->register($provider);
        }
    }

    public function boot(Router $router): void
    {
        // Permission codes look like "module.resource.action".
        // Usage: $user->can('inventory.item.edit'), @can(...), ->middleware('can:inventory.item.view')
        Gate::before(function ($user, string $ability) {
            $permissions = $this->app->make(PermissionService::class);

            if (($user->is_super_admin ?? false) && $permissions->allows($user, $ability)) {
                return true; // active Super Admin: everything
            }
            if (preg_match('/^[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*$/', $ability)) {
                return $permissions->allows($user, $ability);
            }

            return null; // other abilities: normal policies
        });

        $this->loadRoutesFrom(__DIR__ . '/routes/web.php');

        // system e-mail (Administration → E-mail) replaces MAIL_* of .env when switched on
        $this->app->booted(fn () => \App\Core\Support\MailSettings::apply());

        // password rules and session length from Administration → Security
        \Illuminate\Validation\Rules\Password::defaults(fn () => \App\Core\Security\PasswordPolicy::rule());
        $this->app->booted(function (): void {
            if (! $this->app->runningInConsole()) {
                $minutes = (int) \App\Core\Security\SecuritySettings::get('session_minutes');
                if ($minutes >= 5) {
                    config(['session.lifetime' => $minutes]);
                }
            }
        });

        Event::listen(Login::class, function (Login $event): void {
            DB::table('users')->where('id', $event->user->getAuthIdentifier())->update(['last_login_at' => now()]);
        });

        $router->pushMiddlewareToGroup('web', SetDatabaseActor::class);
        $this->app->make(HttpKernel::class)->prependMiddleware(BlockPublicRegistration::class);

        if ($this->app->runningInConsole()) {
            $this->commands([
                SyncModulesCommand::class,
                CreateSuperAdminCommand::class,
                \App\Core\Console\ClearTestDataCommand::class,
            ]);
        }
    }
}
