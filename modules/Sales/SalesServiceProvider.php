<?php

declare(strict_types=1);

namespace Modules\Sales;

use App\Core\Modules\ModuleServiceProvider;
use Illuminate\Console\Scheduling\Schedule;
use Modules\Sales\Services\Crm\Leads;

final class SalesServiceProvider extends ModuleServiceProvider
{
    protected function modulePath(): string
    {
        return __DIR__;
    }

    public function boot(): void
    {
        parent::boot();
        // CRM timers: reminders, escalation to the sales manager, the morning list (cron: artisan schedule:run)
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->call(fn () => Leads::tick())->name('crm-timers')->everyFifteenMinutes()->withoutOverlapping(10);
            // CRM e-mail: read the mailboxes (shared and / or of the salespeople)
            $schedule->call(fn () => \Modules\Sales\Services\Crm\CrmMail::checkAll())->name('crm-mail')->everyFiveMinutes()->withoutOverlapping(15);
        });
    }
}
