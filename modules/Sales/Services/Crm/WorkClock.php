<?php

declare(strict_types=1);

namespace Modules\Sales\Services\Crm;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Illuminate\Support\Facades\DB;

/**
 * Working time for the CRM timers: working days and hours from the CRM settings,
 * holidays from HR (when the HR module is there and it is switched on).
 */
final class WorkClock
{
    /** @var array<string, true>|null */
    private ?array $holidays = null;

    public function __construct(private readonly array $settings)
    {
    }

    public static function make(): self
    {
        return new self(CrmSettings::get());
    }

    public function timezone(): DateTimeZone
    {
        return new DateTimeZone($this->settings['timezone']);
    }

    public function isWorkingDay(DateTimeInterface $day): bool
    {
        $local = DateTimeImmutable::createFromInterface($day)->setTimezone($this->timezone());

        return in_array((int) $local->format('N'), $this->settings['work_days'], true) && ! isset($this->holidays()[$local->format('Y-m-d')]);
    }

    /** $hours of working time after $from (UTC result). */
    public function add(DateTimeInterface $from, float $hours): DateTimeImmutable
    {
        $tz = $this->timezone();
        $t = DateTimeImmutable::createFromInterface($from)->setTimezone($tz);
        $left = (int) round($hours * 60);
        if ($left <= 0 || $this->settings['work_days'] === []) {
            return $t->setTimezone(new DateTimeZone('UTC'));
        }
        for ($i = 0; $i < 400; $i++) {
            $day = $t->format('Y-m-d');
            if ($this->isWorkingDay($t)) {
                $start = new DateTimeImmutable("{$day} {$this->settings['work_start']}", $tz);
                $end = new DateTimeImmutable("{$day} {$this->settings['work_end']}", $tz);
                if ($t < $start) {
                    $t = $start;
                }
                if ($t < $end) {
                    $available = intdiv($end->getTimestamp() - $t->getTimestamp(), 60);
                    if ($available >= $left) {
                        return $t->modify("+{$left} minutes")->setTimezone(new DateTimeZone('UTC'));
                    }
                    $left -= $available;
                }
            }
            $t = (new DateTimeImmutable("{$day} 00:00", $tz))->modify('+1 day');
        }

        return $t->setTimezone(new DateTimeZone('UTC'));
    }

    /** @return array<string, true> */
    private function holidays(): array
    {
        if ($this->holidays === null) {
            $this->holidays = [];
            if ($this->settings['use_holidays']) {
                // to_regclass: no error inside a transaction when the HR module is not installed
                if (DB::selectOne("SELECT to_regclass('hr_holidays') IS NOT NULL AS ok")?->ok) {
                    foreach (DB::table('hr_holidays')->whereIn('kind', ['public', 'company'])
                        ->where('date', '>=', date('Y-m-d', strtotime('-30 days')))->pluck('date') as $d) {
                        $this->holidays[substr((string) $d, 0, 10)] = true;
                    }
                }
            }
        }

        return $this->holidays;
    }
}
