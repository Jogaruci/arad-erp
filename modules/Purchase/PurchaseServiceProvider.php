<?php

declare(strict_types=1);

namespace Modules\Purchase;

use App\Core\Modules\ModuleServiceProvider;
use Illuminate\Console\Scheduling\Schedule;
use Modules\Purchase\Services\DocMail;

final class PurchaseServiceProvider extends ModuleServiceProvider
{
    protected function modulePath(): string
    {
        return __DIR__;
    }

    public function boot(): void
    {
        parent::boot();
        // replies of vendors to RFQs / POs: read the purchase mailbox every 5 minutes (cron: artisan schedule:run)
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->call(fn () => DocMail::check())->name('purchase-mail-check')->everyFiveMinutes()->withoutOverlapping(10);
        });
    }
}
