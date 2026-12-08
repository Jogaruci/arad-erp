<?php

declare(strict_types=1);

namespace Modules\Hr\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Leave: number of days of a request (holidays, weekly offs, sandwich rule, half days), balances
 * (ledger per calendar year), accruals, approval, cancelling, year closing (carry forward / lapse), encashment.
 */
final class LeaveService
{
    public function __construct(private readonly HrCalendar $calendar)
    {
    }

    public function type(int $id): object
    {
        $t = DB::table('hr_leave_types')->where('id', $id)->first();
        abort_if($t === null, 404);

        return $t;
    }

    /**
     * Days of a leave: holidays and weekly offs are not counted, unless the type has the sandwich rule
     * (then every day from the first to the last counts).
     *
     * @return array{days: float, dates: array<string, float>}
     */
    public function compute(int $employeeId, object $type, string $from, string $to, bool $halfStart, bool $halfEnd): array
    {
        if ($to < $from) {
            throw ValidationException::withMessages(['date_to' => 'The last day is before the first day.']);
        }
        if (CarbonImmutable::parse($from)->diffInDays(CarbonImmutable::parse($to)) > 366) {
            throw ValidationException::withMessages(['date_to' => 'A leave request can cover at most one year.']);
        }
        if (($halfStart || $halfEnd) && ! $type->half_day) {
            throw ValidationException::withMessages(['half_start' => "{$type->name} cannot be taken for half a day."]);
        }
        $dates = [];
        foreach ($this->calendar->days($employeeId, $from, $to) as $date => $d) {
            if ($d['kind'] !== 'work' && ! $type->sandwich) {
                continue;
            }
            $dates[$date] = 1.0;
        }
        if ($halfStart && isset($dates[$from])) {
            $dates[$from] = 0.5;
        }
        if ($halfEnd && isset($dates[$to])) {
            $dates[$to] = 0.5;
        }

        return ['days' => array_sum($dates), 'dates' => $dates];
    }

    /** Balance of a year (ledger: openings, accruals, carry forward, taken, adjustments ...). */
    public function balance(int $employeeId, int $typeId, int $year): float
    {
        return (float) DB::table('hr_leave_ledger')->where('employee_id', $employeeId)->where('leave_type_id', $typeId)->where('year', $year)->sum('days');
    }

    public function pendingDays(int $employeeId, int $typeId, int $year, ?int $exceptRequest = null): float
    {
        return (float) DB::table('hr_leave_requests')->where('employee_id', $employeeId)->where('leave_type_id', $typeId)
            ->where('status', 'pending')->whereRaw('extract(year FROM date_from) = ?', [$year])
            ->when($exceptRequest, fn ($q) => $q->where('id', '<>', $exceptRequest))->sum('days');
    }

    /**
     * Balances of one employee for a year, for every active leave type.
     *
     * @return list<array<string, mixed>>
     */
    public function balances(int $employeeId, int $year): array
    {
        $this->ensureAccruals($year, [$employeeId]);
        $gender = DB::table('hr_employees')->where('id', $employeeId)->value('gender');
        $sums = DB::table('hr_leave_ledger')->where('employee_id', $employeeId)->where('year', $year)
            ->groupBy('leave_type_id', 'kind')->selectRaw('leave_type_id, kind, sum(days) AS d')->get();
        $out = [];
        foreach (DB::table('hr_leave_types')->where('is_active', true)->orderBy('sort')->orderBy('code')->get() as $t) {
            if ($t->gender !== null && $gender !== null && $t->gender !== $gender) {
                continue;
            }
            $k = fn (string $kind) => (float) $sums->where('leave_type_id', $t->id)->where('kind', $kind)->sum('d');
            $credited = $k('opening') + $k('accrual') + $k('carry_forward') + $k('adjustment');
            $taken = -$k('taken') + 0.0;
            $balance = $credited - $taken + $k('lapse') + $k('encashment');
            $pending = $this->pendingDays($employeeId, (int) $t->id, $year);
            $out[] = [
                'id' => (int) $t->id, 'code' => $t->code, 'name' => $t->name, 'color' => $t->color, 'is_paid' => (bool) $t->is_paid,
                'allow_negative' => (bool) $t->allow_negative, 'half_day' => (bool) $t->half_day, 'tracked' => $t->accrual !== 'none' || (float) $t->annual_quota > 0 || $credited != 0.0,
                'opening' => $k('opening'), 'accrued' => $k('accrual'), 'carried' => $k('carry_forward'), 'adjusted' => $k('adjustment'),
                'taken' => $taken, 'encashed' => -$k('encashment'), 'lapsed' => -$k('lapse'),
                'balance' => round($balance, 2), 'pending' => $pending, 'available' => round($balance - $pending, 2),
                'encashable' => (bool) $t->encashable, 'document_after_days' => $t->document_after_days !== null ? (float) $t->document_after_days : null,
            ];
        }

        return $out;
    }

    /**
     * Credits the leave earned so far (idempotent): yearly types on 1 January (pro rata for a joining in that year),
     * monthly types 1/12 of the quota for every month worked up to this month.
     *
     * @param list<int>|null $employeeIds null = all active employees
     */
    public function ensureAccruals(int $year, ?array $employeeIds = null): void
    {
        $today = CarbonImmutable::now(\Modules\Hr\Support\HrSettings::tz());
        $lastMonth = $year < $today->year ? 12 : ($year > $today->year ? 0 : $today->month);
        if ($lastMonth === 0) {
            return;
        }
        $types = DB::table('hr_leave_types')->where('is_active', true)->where('accrual', '<>', 'none')->where('annual_quota', '>', 0)->get();
        if ($types->isEmpty()) {
            return;
        }
        $employees = DB::table('hr_employees')
            ->when($employeeIds !== null, fn ($q) => $q->whereIn('id', $employeeIds ?: [0]), fn ($q) => $q->where('status', 'active'))
            ->get(['id', 'join_date', 'exit_date', 'gender']);

        $rows = [];
        foreach ($employees as $e) {
            $join = $e->join_date ? CarbonImmutable::parse($e->join_date) : null;
            $exit = $e->exit_date ? CarbonImmutable::parse($e->exit_date) : null;
            foreach ($types as $t) {
                if ($t->gender !== null && $e->gender !== null && $t->gender !== $e->gender) {
                    continue;
                }
                if ($t->accrual === 'yearly') {
                    $start = CarbonImmutable::create($year, 1, 1);
                    if (($join && $join->year > $year) || ($exit && $exit->lt($start))) {
                        continue;
                    }
                    $months = $join && $join->year === $year ? 13 - $join->month : 12;
                    $days = round((float) $t->annual_quota * $months / 12 * 2) / 2;     // to half days
                    if ($days > 0) {
                        $rows[] = ['employee_id' => $e->id, 'leave_type_id' => $t->id, 'year' => $year, 'days' => $days, 'kind' => 'accrual',
                            'period' => $start->toDateString(), 'note' => $months < 12 ? "Pro rata {$months}/12" : 'Yearly credit'];
                    }
                } else {
                    for ($m = 1; $m <= $lastMonth; $m++) {
                        $start = CarbonImmutable::create($year, $m, 1);
                        if (($join && $join->gt($start->endOfMonth())) || ($exit && $exit->lt($start))) {
                            continue;
                        }
                        $rows[] = ['employee_id' => $e->id, 'leave_type_id' => $t->id, 'year' => $year, 'days' => round((float) $t->annual_quota / 12, 2),
                            'kind' => 'accrual', 'period' => $start->toDateString(), 'note' => 'Monthly credit ' . $start->format('m/Y')];
                    }
                }
            }
        }
        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('hr_leave_ledger')->insertOrIgnore($chunk);
        }
    }

    /** Checks of a new request (type allowed, overlap, notice, length, balance). */
    public function validate(object $employee, object $type, array $calc, string $from, string $to, ?int $exceptRequest = null, bool $checkRules = true): void
    {
        if (! $type->is_active) {
            throw ValidationException::withMessages(['leave_type_id' => 'This leave type is not used any more.']);
        }
        if ($type->gender !== null && $employee->gender !== null && $type->gender !== $employee->gender) {
            throw ValidationException::withMessages(['leave_type_id' => "{$type->name} is not available for this employee."]);
        }
        if ($calc['days'] <= 0) {
            throw ValidationException::withMessages(['date_from' => 'These days are holidays or weekly offs – nothing to take.']);
        }
        $overlap = DB::table('hr_leave_requests')->where('employee_id', $employee->id)->whereIn('status', ['pending', 'approved'])
            ->where('date_from', '<=', $to)->where('date_to', '>=', $from)
            ->when($exceptRequest, fn ($q) => $q->where('id', '<>', $exceptRequest))->value('number');
        if ($overlap) {
            throw ValidationException::withMessages(['date_from' => "These days are already in leave request {$overlap}."]);
        }
        if ($checkRules && $type->max_days !== null && $calc['days'] > (float) $type->max_days) {
            throw ValidationException::withMessages(['date_to' => "{$type->name}: at most {$type->max_days} days at once."]);
        }
        if ($checkRules && $type->min_notice_days !== null) {
            $first = CarbonImmutable::parse($from);
            $today = CarbonImmutable::now(\Modules\Hr\Support\HrSettings::tz())->startOfDay();
            if ($today->diffInDays($first, false) < (int) $type->min_notice_days) {
                throw ValidationException::withMessages(['date_from' => "{$type->name} must be requested at least {$type->min_notice_days} day(s) in advance."]);
            }
        }
        if (! $type->allow_negative) {
            foreach ($this->byYear($calc['dates']) as $year => $days) {
                $this->ensureAccruals($year, [(int) $employee->id]);
                $available = $this->balance((int) $employee->id, (int) $type->id, $year) - $this->pendingDays((int) $employee->id, (int) $type->id, $year, $exceptRequest);
                if ($days > $available + 0.001) {
                    throw ValidationException::withMessages(['leave_type_id' => sprintf('%s: only %s day(s) available in %d.', $type->name, rtrim(rtrim(number_format(max($available, 0), 2), '0'), '.'), $year)]);
                }
            }
        }
    }

    /** Approve: write the days and take them from the balance. */
    public function approve(object $request, int $userId, ?string $note): void
    {
        $type = $this->type((int) $request->leave_type_id);
        $employee = DB::table('hr_employees')->where('id', $request->employee_id)->first();
        $calc = $this->compute((int) $request->employee_id, $type, (string) $request->date_from, (string) $request->date_to, (bool) $request->half_start, (bool) $request->half_end);
        // balance check again (other requests may have been approved meanwhile); pending of this one excluded
        $this->validate($employee, $type, $calc, (string) $request->date_from, (string) $request->date_to, (int) $request->id, checkRules: false);

        DB::table('hr_leave_days')->where('request_id', $request->id)->delete();
        DB::table('hr_leave_ledger')->where('request_id', $request->id)->delete();
        foreach ($calc['dates'] as $date => $portion) {
            DB::table('hr_leave_days')->insert(['request_id' => $request->id, 'employee_id' => $request->employee_id,
                'leave_type_id' => $type->id, 'date' => $date, 'portion' => $portion]);
        }
        foreach ($this->byYear($calc['dates']) as $year => $days) {
            DB::table('hr_leave_ledger')->insert(['employee_id' => $request->employee_id, 'leave_type_id' => $type->id, 'year' => $year,
                'days' => -$days, 'kind' => 'taken', 'request_id' => $request->id, 'note' => $request->number, 'created_by' => $userId]);
        }
        DB::table('hr_leave_requests')->where('id', $request->id)->update(['status' => 'approved', 'days' => $calc['days'],
            'decided_by' => $userId, 'decided_at' => now(), 'decision_note' => $note]);
    }

    /** Reject or cancel: the days return to the balance. */
    public function close(object $request, string $status, int $userId, ?string $note): void
    {
        DB::table('hr_leave_days')->where('request_id', $request->id)->delete();
        DB::table('hr_leave_ledger')->where('request_id', $request->id)->delete();
        DB::table('hr_leave_requests')->where('id', $request->id)->update(['status' => $status,
            'decided_by' => $userId, 'decided_at' => now(), 'decision_note' => $note]);
    }

    /**
     * Year end: the balance of carry-forward types goes to the next year (up to the maximum), the rest lapses.
     *
     * @return array{carried: int, lapsed: int}
     */
    public function closeYear(int $year, int $userId): array
    {
        $this->ensureAccruals($year);
        $carried = 0;
        $lapsed = 0;
        $types = DB::table('hr_leave_types')->get()->keyBy('id');
        $balances = DB::table('hr_leave_ledger')->where('year', $year)->groupBy('employee_id', 'leave_type_id')
            ->selectRaw('employee_id, leave_type_id, sum(days) AS balance')->get();
        foreach ($balances as $b) {
            $t = $types[$b->leave_type_id] ?? null;
            $balance = round((float) $b->balance, 2);
            if ($t === null || $balance <= 0) {
                continue;
            }
            $done = DB::table('hr_leave_ledger')->where('employee_id', $b->employee_id)->where('leave_type_id', $b->leave_type_id)
                ->where('year', $year)->where('kind', 'lapse')->exists();
            if ($done) {
                continue;
            }
            $carry = $t->carry_forward ? ($t->carry_forward_max !== null ? min($balance, (float) $t->carry_forward_max) : $balance) : 0.0;
            if ($carry > 0) {
                DB::table('hr_leave_ledger')->insert(['employee_id' => $b->employee_id, 'leave_type_id' => $t->id, 'year' => $year + 1,
                    'days' => $carry, 'kind' => 'carry_forward', 'note' => "Carried forward from {$year}", 'created_by' => $userId]);
                $carried++;
            }
            DB::table('hr_leave_ledger')->insert(['employee_id' => $b->employee_id, 'leave_type_id' => $t->id, 'year' => $year,
                'days' => -$balance, 'kind' => 'lapse', 'note' => $carry > 0 ? "Year closed ({$carry} carried forward)" : 'Year closed (lapsed)', 'created_by' => $userId]);
            if ($carry < $balance) {
                $lapsed++;
            }
        }

        return ['carried' => $carried, 'lapsed' => $lapsed];
    }

    /** Encashment: days leave the balance and are paid in the payroll of the given month. */
    public function encash(int $employeeId, object $type, int $year, float $days, string $period, int $userId, ?string $note): void
    {
        if (! $type->encashable) {
            throw ValidationException::withMessages(['leave_type_id' => "{$type->name} cannot be encashed."]);
        }
        if ($type->encash_max !== null) {
            $already = -(float) DB::table('hr_leave_ledger')->where('employee_id', $employeeId)->where('leave_type_id', $type->id)
                ->where('year', $year)->where('kind', 'encashment')->sum('days');
            if ($already + $days > (float) $type->encash_max + 0.001) {
                throw ValidationException::withMessages(['days' => "At most {$type->encash_max} days of {$type->name} can be encashed in a year ({$already} already)."]);
            }
        }
        if ($days > $this->balance($employeeId, (int) $type->id, $year) + 0.001) {
            throw ValidationException::withMessages(['days' => 'Not enough balance.']);
        }
        DB::table('hr_leave_ledger')->insert(['employee_id' => $employeeId, 'leave_type_id' => $type->id, 'year' => $year, 'days' => -$days,
            'kind' => 'encashment', 'period' => $period, 'note' => $note ?: 'Encashed', 'created_by' => $userId]);
    }

    /**
     * @param array<string, float> $dates
     * @return array<int, float>
     */
    private function byYear(array $dates): array
    {
        $out = [];
        foreach ($dates as $date => $p) {
            $y = (int) substr($date, 0, 4);
            $out[$y] = ($out[$y] ?? 0) + $p;
        }

        return $out;
    }
}
