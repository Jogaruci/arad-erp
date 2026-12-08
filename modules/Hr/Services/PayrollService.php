<?php

declare(strict_types=1);

namespace Modules\Hr\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Hr\Support\HrSettings;
use Modules\Hr\Support\Sensitive;

/**
 * Payroll of a month: for every employee with a salary structure, the paid days (calendar days − unpaid days:
 * leave without pay, absence when set, days before joining / after leaving), the pay heads (fixed, percent,
 * manual, PF, ESI, Professional Tax, reimbursements, leave encashment), gross, deductions, net pay, cost to company.
 */
final class PayrollService
{
    public function __construct(private readonly AttendanceService $attendance)
    {
    }

    public function runFor(string $period, int $userId): object
    {
        $p = CarbonImmutable::parse($period)->startOfMonth()->toDateString();
        DB::table('hr_payroll_runs')->insertOrIgnore(['period' => $p, 'created_by' => $userId]);

        return DB::table('hr_payroll_runs')->where('period', $p)->first();
    }

    /**
     * (Re)calculates the payslips of a draft month. Manual amounts stay.
     *
     * @param list<int>|null $employeeIds null = everybody employed in the month with a salary
     * @return array{calculated: int, skipped: list<string>}
     */
    public function generate(object $run, ?array $employeeIds = null): array
    {
        if ($run->status !== 'draft') {
            throw ValidationException::withMessages(['general' => 'This payroll month is locked.']);
        }
        $start = CarbonImmutable::parse($run->period);
        $end = $start->endOfMonth()->toDateString();
        $employees = DB::table('hr_employees')
            ->when($employeeIds !== null, fn ($q) => $q->whereIn('id', $employeeIds ?: [0]))
            ->where(fn ($q) => $q->whereNull('join_date')->orWhere('join_date', '<=', $end))
            ->where(fn ($q) => $q->whereNull('exit_date')->orWhere('exit_date', '>=', $start->toDateString()))
            ->when($employeeIds === null, fn ($q) => $q->where(fn ($q2) => $q2->where('status', 'active')->orWhere('exit_date', '>=', $start->toDateString())))
            ->orderBy('name')->get();

        $done = 0;
        $skipped = [];
        foreach ($employees as $e) {
            $salary = $this->salaryAt((int) $e->id, $end);
            if ($salary === null) {
                $skipped[] = "{$e->code} {$e->name}";
                continue;
            }
            $this->calculate($run, $e, $salary);
            $done++;
        }

        return ['calculated' => $done, 'skipped' => $skipped];
    }

    /** Salary structure valid on a date: [salary row, lines keyed by pay head id]. */
    public function salaryAt(int $employeeId, string $date): ?array
    {
        $s = DB::table('hr_salaries')->where('employee_id', $employeeId)->where('effective_from', '<=', $date)->orderByDesc('effective_from')->first();
        if ($s === null) {
            return null;
        }
        $lines = DB::table('hr_salary_lines')->where('salary_id', $s->id)->get()->keyBy('pay_head_id');

        return ['salary' => $s, 'lines' => $lines];
    }

    /**
     * Full-month amounts of a structure (for the salary page: monthly / yearly CTC preview).
     *
     * @return array{earnings: float, deductions: float, employer: float, net: float, lines: list<array<string, mixed>>}
     */
    public function preview(object $employee, array $salary): array
    {
        $r = $this->compute($employee, $salary, (int) CarbonImmutable::now()->daysInMonth, (int) CarbonImmutable::now()->daysInMonth, CarbonImmutable::now()->startOfMonth(), [], 0.0, []);

        return ['earnings' => $r['gross'], 'deductions' => $r['deductions'], 'employer' => $r['employer'], 'net' => $r['net'], 'lines' => $r['lines']];
    }

    public function calculate(object $run, object $employee, array $salary): int
    {
        $start = CarbonImmutable::parse($run->period);
        $end = $start->endOfMonth();
        $daysInMonth = $start->daysInMonth;
        $days = $this->attendance->days($employee, $start->toDateString(), $end->toDateString());

        $lop = round(array_sum(array_column($days, 'unpaid')), 2);
        $paidDays = max(0, round($daysInMonth - $lop, 2));
        $summary = ['present' => 0.0, 'absent' => 0.0, 'no_record' => 0.0, 'holidays' => 0, 'weekly_offs' => 0, 'not_employed' => 0, 'leave' => []];
        foreach ($days as $d) {
            match (true) {
                $d['code'] === 'NE' => $summary['not_employed']++,
                $d['code'] === 'H' => $summary['holidays']++,
                $d['code'] === 'WO' => $summary['weekly_offs']++,
                default => null,
            };
            if ($d['leave'] !== null) {
                $summary['leave'][$d['leave']] = ($summary['leave'][$d['leave']] ?? 0) + $d['leave_portion'];
            }
            $base = preg_replace('/^[A-Z0-9_-]+\+/', '', $d['code']) ?? '';
            if (in_array($base, ['P', 'L', 'OD', 'WFH'], true)) {
                $summary['present'] += 1 - $d['leave_portion'];
            } elseif ($base === 'HD') {
                $summary['present'] += 0.5;
                $summary['absent'] += $d['leave_portion'] > 0 ? 0 : 0.5;
            } elseif ($base === 'A') {
                $summary['absent'] += 1 - $d['leave_portion'];
            } elseif ($base === '-') {
                $summary['no_record'] += 1 - $d['leave_portion'];
            }
        }

        $slip = DB::table('hr_payslips')->where('run_id', $run->id)->where('employee_id', $employee->id)->first();
        $manual = $slip ? DB::table('hr_payslip_lines')->where('payslip_id', $slip->id)->where('is_manual', true)->get()->keyBy('code')->all() : [];

        // reimbursements paid with this month's salary, leave encashment of this month
        $reimb = (float) DB::table('hr_expense_claims')->where('employee_id', $employee->id)->where('pay_via', 'payroll')
            ->where('payroll_month', $start->toDateString())->whereIn('status', ['approved', 'paid'])
            ->sum(DB::raw('COALESCE(approved_amount, amount)'));
        $encash = DB::table('hr_leave_ledger as l')->join('hr_leave_types as t', 't.id', '=', 'l.leave_type_id')
            ->where('l.employee_id', $employee->id)->where('l.kind', 'encashment')->where('l.period', $start->toDateString())
            ->get(['l.days', 't.encash_basis', 't.code'])->all();

        $r = $this->compute($employee, $salary, $daysInMonth, $paidDays, $start, $manual, $reimb, $encash);

        $snapshot = $this->snapshot($employee);
        $data = [
            'snapshot' => json_encode($snapshot, JSON_UNESCAPED_UNICODE), 'days_in_month' => $daysInMonth, 'paid_days' => $paidDays, 'lop_days' => $lop,
            'attendance' => json_encode($summary), 'gross' => $r['gross'], 'total_deductions' => $r['deductions'], 'net_pay' => $r['net'],
            'employer_cost' => round($r['gross'] + $r['employer'], 2), 'calculated_at' => now(),
        ];
        if ($slip) {
            DB::table('hr_payslips')->where('id', $slip->id)->update($data);
            $slipId = (int) $slip->id;
            DB::table('hr_payslip_lines')->where('payslip_id', $slipId)->delete();
        } else {
            $slipId = (int) DB::table('hr_payslips')->insertGetId($data + ['run_id' => $run->id, 'employee_id' => $employee->id]);
        }
        foreach ($r['lines'] as $i => $l) {
            DB::table('hr_payslip_lines')->insert([
                'payslip_id' => $slipId, 'pay_head_id' => $l['pay_head_id'], 'code' => $l['code'], 'name' => $l['name'], 'kind' => $l['kind'],
                'full_amount' => $l['full_amount'], 'amount' => $l['amount'], 'is_manual' => $l['is_manual'], 'on_payslip' => $l['on_payslip'], 'sort' => $i,
            ]);
        }

        return $slipId;
    }

    /**
     * The calculation itself (no database writes).
     *
     * @param array<string, object> $manual existing manual lines by code
     * @param list<object> $encash
     * @return array{gross: float, deductions: float, employer: float, net: float, lines: list<array<string, mixed>>}
     */
    public function compute(object $employee, array $salary, int $daysInMonth, float $paidDays, CarbonImmutable $period, array $manual, float $reimb, array $encash): array
    {
        $heads = DB::table('hr_pay_heads')->where('is_active', true)->orderBy('sort')->orderBy('id')->get();
        $lines = $salary['lines'];
        $ratio = $daysInMonth > 0 ? $paidDays / $daysInMonth : 0.0;
        $money = fn (float $v) => HrSettings::money($v);
        $pf = (array) HrSettings::get('payroll.pf');
        $esi = (array) HrSettings::get('payroll.esi');
        $pt = (array) HrSettings::get('payroll.pt');

        $full = [];     // code => full-month amount
        $amt = [];      // code => amount this month
        $out = [];
        $add = function (object $h, ?float $fullAmount, float $amount, bool $isManual = false) use (&$out, &$full, &$amt): void {
            $full[$h->code] = $fullAmount ?? $amount;
            $amt[$h->code] = $amount;
            $out[] = ['pay_head_id' => (int) $h->id, 'code' => $h->code, 'name' => $h->name, 'kind' => $h->kind, 'full_amount' => $fullAmount,
                'amount' => $amount, 'is_manual' => $isManual, 'on_payslip' => (bool) $h->on_payslip, 'h' => $h];
        };

        // 1) earnings and fixed / percent / manual heads in their order (percent may use heads above it)
        foreach ($heads as $h) {
            if (isset($manual[$h->code]) && ! in_array($h->calc, ['pf_employee', 'pf_employer', 'esi_employee', 'esi_employer', 'pt'], true)) {
                $add($h, $manual[$h->code]->full_amount !== null ? (float) $manual[$h->code]->full_amount : null, (float) $manual[$h->code]->amount, true);
                continue;
            }
            $line = $lines[$h->id] ?? null;
            switch ($h->calc) {
                case 'fixed':
                    if ($line === null || $line->amount === null || (float) $line->amount == 0.0) {
                        break;
                    }
                    $f = (float) $line->amount;
                    $add($h, $f, $money($h->prorate ? $f * $ratio : $f));
                    break;
                case 'percent':
                    if ($line === null) {
                        break;
                    }
                    $pct = (float) ($line->percent ?? $h->percent ?? 0);
                    $codes = trim((string) $h->percent_of, '{}') === '' ? [] : explode(',', trim((string) $h->percent_of, '{}'));
                    $baseFull = 0.0;
                    foreach ($codes as $c) {
                        $baseFull += $full[trim($c, '" ')] ?? 0;
                    }
                    $f = round($baseFull * $pct / 100, 2);
                    if ($f != 0.0) {
                        $add($h, $f, $money($h->prorate ? $f * $ratio : $f));
                    }
                    break;
                case 'reimbursement':
                    if ($reimb > 0) {
                        $add($h, null, round($reimb, 2));
                    }
                    break;
                case 'encashment':
                    $v = 0.0;
                    foreach ($encash as $e) {
                        $basis = $e->encash_basis === 'gross' ? $this->sumFull($full, $heads, fn ($x) => $x->kind === 'earning' && in_array($x->calc, ['fixed', 'percent'], true))
                            : $this->sumFull($full, $heads, fn ($x) => (bool) $x->pf_base);
                        $v += abs((float) $e->days) * $basis / max($daysInMonth, 1);
                    }
                    if ($v > 0) {
                        $add($h, null, $money($v));
                    }
                    break;
                default:
                    break;   // manual without amount, statutory: below
            }
        }

        // 2) statutory heads
        $earnAmt = fn (callable $f) => array_sum(array_map(fn ($l) => $l['kind'] === 'earning' && $f($l['h']) ? $l['amount'] : 0, $out));
        $earnFull = fn (callable $f) => array_sum(array_map(fn ($l) => $l['kind'] === 'earning' && $f($l['h']) ? ($l['full_amount'] ?? $l['amount']) : 0, $out));
        $pfWage = $earnAmt(fn ($h) => (bool) $h->pf_base);
        if (! empty($pf['apply_ceiling']) && (float) ($pf['wage_ceiling'] ?? 0) > 0) {
            $pfWage = min($pfWage, (float) $pf['wage_ceiling']);
        }
        $esiGrossFull = $earnFull(fn ($h) => (bool) $h->esi_base && in_array($h->calc, ['fixed', 'percent'], true));
        $esiGross = $earnAmt(fn ($h) => (bool) $h->esi_base);
        $esiApplies = $employee->esi_enabled && $esiGrossFull <= (float) ($esi['gross_limit'] ?? 21000);
        $ptGross = $earnAmt(fn ($h) => $h->calc !== 'reimbursement');
        $ceil = fn (float $v) => HrSettings::get('payroll.rounding') === 'paise' ? ceil($v * 100) / 100 : ceil($v);

        foreach ($heads as $h) {
            $v = null;
            switch ($h->calc) {
                case 'pf_employee':
                    $v = $employee->pf_enabled ? $money($pfWage * (float) ($pf['rate_employee'] ?? 12) / 100) : null;
                    break;
                case 'pf_employer':
                    $v = $employee->pf_enabled ? $money($pfWage * (float) ($pf['rate_employer'] ?? 12) / 100) : null;
                    break;
                case 'esi_employee':
                    $v = $esiApplies ? $ceil($esiGross * (float) ($esi['rate_employee'] ?? 0.75) / 100) : null;
                    break;
                case 'esi_employer':
                    $v = $esiApplies ? $ceil($esiGross * (float) ($esi['rate_employer'] ?? 3.25) / 100) : null;
                    break;
                case 'pt':
                    $v = $employee->pt_enabled ? $this->professionalTax($ptGross, (array) ($pt['slabs'] ?? []), $period->month) : null;
                    break;
                default:
                    continue 2;
            }
            if (isset($manual[$h->code])) {                       // statutory amount changed by hand
                $add($h, null, (float) $manual[$h->code]->amount, true);
            } elseif ($v !== null && $v > 0) {
                $add($h, null, (float) $v);
            }
        }

        // keep the order of the heads
        $order = $heads->pluck('sort', 'code')->all();
        usort($out, fn ($a, $b) => [$order[$a['code']] ?? 0, $a['code']] <=> [$order[$b['code']] ?? 0, $b['code']]);

        $gross = round(array_sum(array_map(fn ($l) => $l['kind'] === 'earning' ? $l['amount'] : 0, $out)), 2);
        $ded = round(array_sum(array_map(fn ($l) => $l['kind'] === 'deduction' ? $l['amount'] : 0, $out)), 2);
        $employer = round(array_sum(array_map(fn ($l) => $l['kind'] === 'employer' ? $l['amount'] : 0, $out)), 2);
        foreach ($out as &$l) {
            unset($l['h']);
        }

        return ['gross' => $gross, 'deductions' => $ded, 'employer' => $employer, 'net' => $money($gross - $ded), 'lines' => $out];
    }

    /** @param list<array{from?: mixed, to?: mixed, amount?: mixed, february?: mixed}> $slabs */
    public function professionalTax(float $gross, array $slabs, int $month): ?float
    {
        foreach ($slabs as $s) {
            $from = (float) ($s['from'] ?? 0);
            $to = isset($s['to']) && $s['to'] !== '' && $s['to'] !== null ? (float) $s['to'] : null;
            if ($gross >= $from && ($to === null || $gross <= $to)) {
                $feb = $s['february'] ?? null;

                return (float) ($month === 2 && $feb !== null && $feb !== '' ? $feb : ($s['amount'] ?? 0));
            }
        }

        return null;
    }

    /** Lock: payslips final, reimbursements marked paid, employees can see their payslips. */
    public function lock(object $run, int $userId): void
    {
        DB::table('hr_payroll_runs')->where('id', $run->id)->update(['status' => 'locked', 'locked_by' => $userId, 'locked_at' => now()]);
        $slips = DB::table('hr_payslips')->where('run_id', $run->id)->pluck('id', 'employee_id');
        foreach ($slips as $employeeId => $slipId) {
            DB::table('hr_expense_claims')->where('employee_id', $employeeId)->where('pay_via', 'payroll')->where('payroll_month', $run->period)
                ->where('status', 'approved')->update(['status' => 'paid', 'paid_at' => now(), 'payslip_id' => $slipId, 'paid_note' => 'Paid with the salary']);
        }
    }

    public function reopen(object $run): void
    {
        DB::table('hr_expense_claims')->whereIn('payslip_id', DB::table('hr_payslips')->where('run_id', $run->id)->pluck('id'))
            ->update(['status' => 'approved', 'paid_at' => null, 'payslip_id' => null, 'paid_note' => null]);
        DB::table('hr_payroll_runs')->where('id', $run->id)->update(['status' => 'draft', 'locked_by' => null, 'locked_at' => null, 'paid_at' => null]);
    }

    /** @return array<string, mixed> */
    public function snapshot(object $e): array
    {
        $lookup = fn (string $table, $id) => $id ? DB::table($table)->where('id', $id)->value('name') : null;

        return [
            'name' => $e->name, 'code' => $e->code, 'position' => $lookup('hr_positions', $e->position_id), 'department' => $lookup('hr_departments', $e->department_id),
            'location' => $lookup('hr_work_locations', $e->work_location_id), 'join_date' => $e->join_date, 'exit_date' => $e->exit_date,
            'pan' => Sensitive::show($e->pan_enc, true), 'bank_name' => $e->bank_name, 'bank_account' => Sensitive::mask(Sensitive::decrypt($e->bank_account_enc)),
            'ifsc' => $e->bank_ifsc, 'uan' => $e->uan, 'pf_number' => $e->pf_number, 'esi_number' => $e->esi_number, 'email' => $e->email ?: $e->personal_email,
        ];
    }

    /** @param array<string, float> $full */
    private function sumFull(array $full, $heads, callable $filter): float
    {
        $sum = 0.0;
        foreach ($heads as $h) {
            if ($filter($h)) {
                $sum += $full[$h->code] ?? 0;
            }
        }

        return $sum;
    }
}
