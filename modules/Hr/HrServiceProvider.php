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

        // password reset link / login code also to the employee's work or personal e-mail when ticked on the employee page
        $this->app->instance('erp.recovery.emails', static function (int $userId): array {
            try {
                $e = DB::table('hr_employees')->where('user_id', $userId)->first(['email', 'personal_email', 'reset_work_email', 'reset_personal_email']);
            } catch (Throwable) {
                return [];
            }
            if ($e === null) {
                return [];
            }

            return array_values(array_filter([$e->reset_work_email ? $e->email : null, $e->reset_personal_email ? $e->personal_email : null]));
        });

        // the account has no usable e-mail at all (company e-mail not made yet): the personal, else the work e-mail of the employee
        $this->app->instance('erp.recovery.fallback', static function (int $userId): array {
            try {
                $e = DB::table('hr_employees')->where('user_id', $userId)->first(['email', 'personal_email']);
            } catch (Throwable) {
                return [];
            }

            return $e === null ? [] : array_values(array_filter([$e->personal_email ?: $e->email]));
        });

        // "Forgot password" with the personal / work e-mail of the employee: the account it belongs to (only one employee may have it)
        $this->app->instance('erp.recovery.lookup', static function (string $email): ?int {
            try {
                $ids = DB::table('hr_employees')->whereNotNull('user_id')
                    ->where(fn ($q) => $q->whereRaw('lower(personal_email) = lower(?)', [$email])->orWhereRaw('lower(email) = lower(?)', [$email]))
                    ->limit(2)->pluck('user_id')->all();
            } catch (Throwable) {
                return null;
            }

            return count($ids) === 1 ? (int) $ids[0] : null;
        });
    }
}
