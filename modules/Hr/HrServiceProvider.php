<?php

declare(strict_types=1);

namespace Modules\Hr;

use App\Core\Modules\ModuleServiceProvider;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Hr\Services\AttendanceService;
use Modules\Hr\Services\HrCalendar;
use Modules\Hr\Services\LeaveService;
use Modules\Hr\Services\PayrollService;
use Throwable;

final class HrServiceProvider extends ModuleServiceProvider
{
    protected function modulePath(): string
    {
        return __DIR__;
    }

    public function register(): void
    {
        parent::register();
        // one calendar per request (it caches shifts and holidays)
        $this->app->scoped(HrCalendar::class);
        $this->app->scoped(LeaveService::class);
        $this->app->scoped(AttendanceService::class);
        $this->app->scoped(PayrollService::class);

        // log in with the employee username or code ("ARAD066") instead of the e-mail of the linked user account
        $this->app->instance('erp.login.resolver', static function (string $login): ?string {
            try {
                if (! Schema::hasTable('hr_employees')) {
                    return null;
                }

                return DB::table('hr_employees as e')->join('users as u', 'u.id', '=', 'e.user_id')
                    ->where(fn ($q) => $q->whereRaw('upper(e.username) = upper(?)', [trim($login)])->orWhereRaw('upper(e.code) = upper(?)', [trim($login)]))
                    ->orderByRaw('upper(e.username) = upper(?) DESC', [trim($login)])->value('u.email');
            } catch (Throwable) {
                return null;
            }
        });
    }
}
