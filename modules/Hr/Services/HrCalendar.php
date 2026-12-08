<?php

declare(strict_types=1);

namespace Modules\Hr\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Which shift an employee works on a day, and whether the day is a holiday or a weekly off.
 * Shift: own assignment for the date > assignment of the employee's group > the default shift.
 */
final class HrCalendar
{
    /** @var array<int, object>|null */
    private ?array $shifts = null;
    /** @var array<string, array<string, array{name: string, kind: string}>> */
    private array $holidayCache = [];

    /** @return array<int, object> all shifts by id (weekly_off decoded) */
    public function shifts(): array
    {
        if ($this->shifts === null) {
            $this->shifts = [];
            foreach (DB::table('hr_shifts')->orderBy('sort')->orderBy('id')->get() as $s) {
                $s->weekly_off = json_decode((string) $s->weekly_off, true) ?: [];
                $this->shifts[(int) $s->id] = $s;
            }
        }

        return $this->shifts;
    }

    public function defaultShift(): ?object
    {
        foreach ($this->shifts() as $s) {
            if ($s->is_default) {
                return $s;
            }
        }

        return array_values($this->shifts())[0] ?? null;
    }

    /**
     * Shift for every date of a period.
     *
     * @return array<string, object|null> date (Y-m-d) => shift
     */
    public function shiftsFor(int $employeeId, string $from, string $to): array
    {
        $groupId = DB::table('hr_employees')->where('id', $employeeId)->value('group_id');
        $rows = DB::table('hr_shift_assignments')
            ->where(fn ($q) => $q->where('employee_id', $employeeId)->when($groupId, fn ($q2) => $q2->orWhere('group_id', $groupId)))
            ->where('date_from', '<=', $to)
            ->where(fn ($q) => $q->whereNull('date_to')->orWhere('date_to', '>=', $from))
            ->orderBy('date_from')->orderBy('id')
            ->get(['shift_id', 'employee_id', 'date_from', 'date_to']);

        $shifts = $this->shifts();
        $default = $this->defaultShift();
        $out = [];
        for ($d = CarbonImmutable::parse($from); $d->lte(CarbonImmutable::parse($to)); $d = $d->addDay()) {
            $date = $d->toDateString();
            $own = null;
            $group = null;
            foreach ($rows as $r) {          // later date_from wins (rows are ordered)
                if ($r->date_from <= $date && ($r->date_to === null || $r->date_to >= $date)) {
                    if ($r->employee_id !== null) {
                        $own = $r->shift_id;
                    } else {
                        $group = $r->shift_id;
                    }
                }
            }
            $id = $own ?? $group;
            $out[$date] = $id !== null ? ($shifts[(int) $id] ?? $default) : $default;
        }

        return $out;
    }

    public function shiftFor(int $employeeId, string $date): ?object
    {
        return $this->shiftsFor($employeeId, $date, $date)[$date] ?? null;
    }

    /** Weekly off by the shift rules: [{"day":7}, {"day":6,"weeks":[2,4]}]. */
    public static function isWeeklyOff(?object $shift, string $date): bool
    {
        $rules = $shift?->weekly_off ?? [['day' => 7]];
        $d = CarbonImmutable::parse($date);
        $dow = $d->dayOfWeekIso;
        $nth = intdiv($d->day - 1, 7) + 1;      // 1st, 2nd ... occurrence of this weekday in the month
        foreach ((array) $rules as $r) {
            if ((int) ($r['day'] ?? 0) !== $dow) {
                continue;
            }
            $weeks = array_map('intval', (array) ($r['weeks'] ?? []));
            if ($weeks === [] || in_array($nth, $weeks, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Holidays (public and company; optional holidays are working days unless taken as leave).
     *
     * @return array<string, array{name: string, kind: string}>
     */
    public function holidays(string $from, string $to, bool $withOptional = false): array
    {
        $key = "{$from}|{$to}|" . (int) $withOptional;
        if (! isset($this->holidayCache[$key])) {
            $this->holidayCache[$key] = DB::table('hr_holidays')->whereBetween('date', [$from, $to])
                ->when(! $withOptional, fn ($q) => $q->where('kind', '<>', 'optional'))
                ->orderBy('date')->get(['date', 'name', 'kind'])
                ->mapWithKeys(fn ($h) => [(string) $h->date => ['name' => $h->name, 'kind' => $h->kind]])->all();
        }

        return $this->holidayCache[$key];
    }

    /**
     * Kind of each day for an employee: work | holiday | weekly_off.
     *
     * @return array<string, array{kind: string, shift: ?object, holiday: ?string}>
     */
    public function days(int $employeeId, string $from, string $to): array
    {
        $holidays = $this->holidays($from, $to);
        $out = [];
        foreach ($this->shiftsFor($employeeId, $from, $to) as $date => $shift) {
            $kind = isset($holidays[$date]) ? 'holiday' : (self::isWeeklyOff($shift, $date) ? 'weekly_off' : 'work');
            $out[$date] = ['kind' => $kind, 'shift' => $shift, 'holiday' => $holidays[$date]['name'] ?? null];
        }

        return $out;
    }
}
