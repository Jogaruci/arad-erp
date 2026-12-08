<?php

declare(strict_types=1);

namespace Modules\Hr\Http\Controllers;

use App\Core\Support\Settings;
use App\Core\Support\SimpleXlsx;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Hr\Services\PayrollService;
use Modules\Hr\Services\PayslipDocument;
use Modules\Hr\Support\HrAccess;
use Modules\Hr\Support\HrSettings;
use Modules\Hr\Support\Sensitive;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;

/** Payroll months, payslips (search across months), calculation, manual amounts, lock, PDF, e-mail, salary register. */
final class PayrollController extends HrController
{
    public function __construct(private readonly PayrollService $payroll, private readonly PayslipDocument $doc)
    {
    }

    public function index(Request $request): Response
    {
        $f = $request->validate([
            'year' => ['nullable', 'integer', 'min:2000', 'max:2100'],
            'month' => ['nullable', 'integer', 'min:1', 'max:12'],
            'employee' => ['nullable', 'integer'],
            'department' => ['nullable', 'integer'],
            'status' => ['nullable', 'string', 'max:20'],
        ]);
        $runs = DB::table('hr_payroll_runs as r')->leftJoin('hr_payslips as p', 'p.run_id', '=', 'r.id')
            ->groupBy('r.id')->orderByDesc('r.period')
            ->selectRaw('r.id, r.uuid, r.period, r.status, r.locked_at, r.paid_at, count(p.id) AS slips, COALESCE(sum(p.gross), 0) AS gross,
                COALESCE(sum(p.total_deductions), 0) AS deductions, COALESCE(sum(p.net_pay), 0) AS net, COALESCE(sum(p.employer_cost), 0) AS cost')
            ->get();
        $latest = $runs->first();

        $filtered = ($f['year'] ?? null) || ($f['month'] ?? null) || ($f['employee'] ?? null) || ($f['department'] ?? null);
        $slips = DB::table('hr_payslips as p')->join('hr_payroll_runs as r', 'r.id', '=', 'p.run_id')->join('hr_employees as e', 'e.id', '=', 'p.employee_id')
            ->when($f['year'] ?? null, fn ($q, $v) => $q->whereRaw('extract(year FROM r.period) = ?', [$v]))
            ->when($f['month'] ?? null, fn ($q, $v) => $q->whereRaw('extract(month FROM r.period) = ?', [$v]))
            ->when($f['employee'] ?? null, fn ($q, $v) => $q->where('p.employee_id', $v))
            ->when($f['department'] ?? null, fn ($q, $v) => $q->where('e.department_id', $v))
            ->when(! $filtered && $latest, fn ($q) => $q->where('p.run_id', $latest->id))
            ->when(! $filtered && ! $latest, fn ($q) => $q->whereRaw('false'))
            ->orderByDesc('r.period')->orderBy('e.name')->limit(1000)
            ->get(['p.uuid', 'p.paid_days', 'p.lop_days', 'p.gross', 'p.total_deductions', 'p.net_pay', 'p.employer_cost', 'p.emailed_at', 'p.email_error',
                'r.period', 'r.status', 'r.uuid as run', 'e.uuid as employee_uuid', 'e.code', 'e.name']);

        return Inertia::render('hr/Payroll', [
            'runs' => $runs,
            'latest' => $latest?->period,
            'slips' => $slips,
            'filtered' => (bool) $filtered,
            'filters' => ['year' => $f['year'] ?? null, 'month' => $f['month'] ?? null, 'employee' => $f['employee'] ?? null, 'department' => $f['department'] ?? null],
            'nextMonth' => $latest ? CarbonImmutable::parse($latest->period)->addDays(32)->format('Y-m') : CarbonImmutable::now(HrSettings::tz())->subDays(20)->format('Y-m'),
            'options' => $this->options(),
            'can' => ['manage' => $request->user()->can('hr.payroll.manage'), 'approve' => $request->user()->can('hr.payroll.approve')],
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $month = $request->validate(['month' => ['required', 'date_format:Y-m']])['month'];
        $r = $this->guardWrite(function () use ($month, $request): array {
            $run = $this->payroll->runFor($month . '-01', $this->userId($request));
            if ($run->status !== 'draft') {
                throw ValidationException::withMessages(['month' => 'This month is already locked.']);
            }

            return ['run' => $run, 'result' => $this->payroll->generate($run)];
        });

        return redirect()->route('hr.payroll.show', $r['run']->uuid)->with('success', $this->message($r['result']));
    }

    public function show(Request $request, string $uuid): Response
    {
        $run = $this->run($uuid);
        $slips = DB::table('hr_payslips as p')->join('hr_employees as e', 'e.id', '=', 'p.employee_id')
            ->leftJoin('hr_departments as d', 'd.id', '=', 'e.department_id')
            ->where('p.run_id', $run->id)->orderBy('e.name')
            ->get(['p.id', 'p.uuid', 'p.paid_days', 'p.lop_days', 'p.days_in_month', 'p.attendance', 'p.gross', 'p.total_deductions', 'p.net_pay', 'p.employer_cost',
                'p.note', 'p.emailed_at', 'p.email_error', 'p.calculated_at', 'e.uuid as employee_uuid', 'e.code', 'e.name', 'e.email', 'e.personal_email', 'd.name as department']);
        $lines = DB::table('hr_payslip_lines')->whereIn('payslip_id', $slips->pluck('id')->all() ?: [0])->orderBy('sort')->get()->groupBy('payslip_id');
        foreach ($slips as $s) {
            $s->attendance = json_decode((string) $s->attendance, true);
            $s->lines = ($lines[$s->id] ?? collect())->map(fn ($l) => ['code' => $l->code, 'name' => $l->name, 'kind' => $l->kind, 'amount' => (float) $l->amount,
                'full_amount' => $l->full_amount !== null ? (float) $l->full_amount : null, 'is_manual' => (bool) $l->is_manual])->values();
            unset($s->id);
        }
        $start = CarbonImmutable::parse($run->period);
        $missing = DB::table('hr_employees as e')->where(fn ($q) => $q->where('e.status', 'active')->orWhere('e.exit_date', '>=', $start->toDateString()))
            ->where(fn ($q) => $q->whereNull('e.join_date')->orWhere('e.join_date', '<=', $start->endOfMonth()->toDateString()))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('hr_payslips as p')->whereColumn('p.employee_id', 'e.id')->where('p.run_id', $run->id))
            ->orderBy('e.name')->get(['e.uuid', 'e.code', 'e.name', DB::raw('EXISTS (SELECT 1 FROM hr_salaries s WHERE s.employee_id = e.id) AS has_salary')]);

        return Inertia::render('hr/PayrollRun', [
            'run' => $run,
            'slips' => $slips,
            'missing' => $missing,
            'heads' => DB::table('hr_pay_heads')->where('is_active', true)->orderBy('sort')->get(['code', 'name', 'kind', 'calc']),
            'mailReady' => ! in_array((string) config('mail.default'), ['log', 'array'], true),
            'can' => ['manage' => $request->user()->can('hr.payroll.manage'), 'approve' => $request->user()->can('hr.payroll.approve')],
        ]);
    }

    public function calculate(Request $request, string $uuid): RedirectResponse
    {
        $run = $this->run($uuid);
        $ids = $request->validate(['employees' => ['nullable', 'array'], 'employees.*' => ['uuid']])['employees'] ?? null;
        $employeeIds = $ids ? DB::table('hr_employees')->whereIn('uuid', $ids)->pluck('id')->map(fn ($v) => (int) $v)->all() : null;
        $result = $this->guardWrite(fn () => $this->payroll->generate($run, $employeeIds));

        return back()->with('success', $this->message($result));
    }

    /** Manual amounts of one payslip ({code, amount}; amount null = back to the calculated value). */
    public function lines(Request $request, string $uuid): RedirectResponse
    {
        $slip = DB::table('hr_payslips')->where('uuid', $uuid)->first();
        abort_if($slip === null, 404);
        $run = DB::table('hr_payroll_runs')->where('id', $slip->run_id)->first();
        abort_unless($run->status === 'draft', 422, 'This month is locked.');
        $d = $request->validate([
            'lines' => ['array', 'max:50'],
            'lines.*.code' => ['required', 'string', 'exists:hr_pay_heads,code'],
            'lines.*.amount' => ['nullable', 'numeric', 'min:0', 'max:100000000'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);
        $this->guardWrite(function () use ($slip, $run, $d): void {
            foreach ($d['lines'] ?? [] as $l) {
                $h = DB::table('hr_pay_heads')->where('code', $l['code'])->first();
                DB::table('hr_payslip_lines')->where('payslip_id', $slip->id)->where('code', $h->code)->delete();
                if ($l['amount'] !== null) {
                    DB::table('hr_payslip_lines')->insert(['payslip_id' => $slip->id, 'pay_head_id' => $h->id, 'code' => $h->code, 'name' => $h->name,
                        'kind' => $h->kind, 'amount' => $l['amount'], 'is_manual' => true, 'on_payslip' => $h->on_payslip]);
                }
            }
            DB::table('hr_payslips')->where('id', $slip->id)->update(['note' => $d['note'] ?? null]);
            $employee = DB::table('hr_employees')->where('id', $slip->employee_id)->first();
            $salary = $this->payroll->salaryAt((int) $employee->id, CarbonImmutable::parse($run->period)->endOfMonth()->toDateString());
            if ($salary) {
                $this->payroll->calculate($run, $employee, $salary);
            }
        });

        return back()->with('success', 'Payslip updated.');
    }

    public function destroySlip(string $uuid): RedirectResponse
    {
        $slip = DB::table('hr_payslips')->where('uuid', $uuid)->first();
        abort_if($slip === null, 404);
        $this->guardWrite(fn () => DB::table('hr_payslips')->where('id', $slip->id)->delete());

        return back()->with('success', 'Payslip removed from this month.');
    }

    public function lock(Request $request, string $uuid): RedirectResponse
    {
        $run = $this->run($uuid);
        abort_unless($run->status === 'draft', 422);
        abort_if(! DB::table('hr_payslips')->where('run_id', $run->id)->exists(), 422, 'No payslips in this month.');
        $this->guardWrite(fn () => $this->payroll->lock($run, $this->userId($request)));

        return back()->with('success', 'Payroll locked. Employees with access can see their payslips; payslips can now be sent.');
    }

    public function reopen(string $uuid): RedirectResponse
    {
        $run = $this->run($uuid);
        abort_unless($run->status === 'locked', 422, 'Only a locked (not yet paid) month can be opened again.');
        $this->guardWrite(fn () => $this->payroll->reopen($run));

        return back()->with('success', 'The month is open for changes again.');
    }

    public function paid(string $uuid): RedirectResponse
    {
        $run = $this->run($uuid);
        abort_unless($run->status === 'locked', 422, 'Lock the month first.');
        DB::table('hr_payroll_runs')->where('id', $run->id)->update(['status' => 'paid', 'paid_at' => now()]);

        return back()->with('success', 'Salaries marked as paid.');
    }

    public function destroy(string $uuid): RedirectResponse
    {
        $run = $this->run($uuid);
        abort_unless($run->status === 'draft', 422, 'A locked month cannot be removed.');
        $this->guardWrite(fn () => DB::table('hr_payroll_runs')->where('id', $run->id)->delete());

        return redirect()->route('hr.payroll.index')->with('success', 'Payroll month removed.');
    }

    /** PDF of a payslip: payroll staff, or the employee (own, locked month, with the right to see payslips). */
    public function pdf(Request $request, string $uuid): \Illuminate\Http\Response
    {
        $slip = DB::table('hr_payslips as p')->join('hr_payroll_runs as r', 'r.id', '=', 'p.run_id')->where('p.uuid', $uuid)->first(['p.id', 'p.employee_id', 'r.status']);
        abort_if($slip === null, 404);
        $u = $request->user();
        $me = HrAccess::employee($u);
        $own = $me && (int) $me->id === (int) $slip->employee_id && $u->can('hr.self.payslip') && $slip->status !== 'draft';
        abort_unless($u->can('hr.payroll.view') || $own, 403);

        return response($this->doc->pdf((int) $slip->id), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => ($request->boolean('download') ? 'attachment' : 'inline') . '; filename="' . $this->doc->fileName((int) $slip->id) . '"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** Sends the payslips by e-mail (all of the month, or the chosen ones). */
    public function email(Request $request, string $uuid): RedirectResponse
    {
        $run = $this->run($uuid);
        abort_if($run->status === 'draft', 422, 'Lock the month before sending payslips.');
        $only = $request->validate(['slips' => ['nullable', 'array'], 'slips.*' => ['uuid'], 'resend' => ['boolean']]);
        $slips = DB::table('hr_payslips as p')->join('hr_employees as e', 'e.id', '=', 'p.employee_id')->where('p.run_id', $run->id)
            ->when($only['slips'] ?? null, fn ($q, $v) => $q->whereIn('p.uuid', $v))
            ->when(empty($only['resend']) && empty($only['slips']), fn ($q) => $q->whereNull('p.emailed_at'))
            ->get(['p.id', 'p.uuid', 'e.name', 'e.email', 'e.personal_email']);
        $company = Settings::company();
        $companyName = (string) (($company['name'] ?? '') ?: config('erp.company_name'));
        $month = CarbonImmutable::parse($run->period)->format('F Y');
        $sent = 0;
        $failed = 0;
        foreach ($slips as $s) {
            $to = $s->email ?: $s->personal_email;
            if (! $to) {
                DB::table('hr_payslips')->where('id', $s->id)->update(['email_error' => 'No e-mail address']);
                $failed++;
                continue;
            }
            $vars = ['{name}' => $s->name, '{month}' => $month, '{company}' => $companyName];
            $subject = strtr((string) HrSettings::get('payslip.email_subject'), $vars);
            $body = strtr((string) HrSettings::get('payslip.email_body'), $vars);
            try {
                $pdf = $this->doc->pdf((int) $s->id);
                $file = $this->doc->fileName((int) $s->id);
                Mail::raw($body, function ($m) use ($to, $s, $subject, $pdf, $file): void {
                    $m->to($to, $s->name)->subject($subject)->attachData($pdf, $file, ['mime' => 'application/pdf']);
                });
                DB::table('hr_payslips')->where('id', $s->id)->update(['emailed_at' => now(), 'email_error' => null]);
                $sent++;
            } catch (Throwable $e) {
                report($e);
                DB::table('hr_payslips')->where('id', $s->id)->update(['email_error' => mb_substr($e->getMessage(), 0, 300)]);
                $failed++;
            }
        }

        return back()->with($failed ? 'error' : 'success', "{$sent} payslip(s) sent" . ($failed ? ", {$failed} not sent (see the e-mail column)." : '.'));
    }

    /** Salary register (XLSX): one row per employee, a column per pay head; bank columns for the transfer. */
    public function export(Request $request, string $uuid): BinaryFileResponse
    {
        $run = $this->run($uuid);
        $full = $request->user()->can('hr.employee.sensitive');
        $slips = DB::table('hr_payslips as p')->join('hr_employees as e', 'e.id', '=', 'p.employee_id')->where('p.run_id', $run->id)->orderBy('e.name')
            ->get(['p.id', 'p.snapshot', 'p.days_in_month', 'p.paid_days', 'p.lop_days', 'p.gross', 'p.total_deductions', 'p.net_pay', 'p.employer_cost', 'e.bank_account_enc', 'e.bank_ifsc', 'e.bank_name']);
        $lines = DB::table('hr_payslip_lines')->whereIn('payslip_id', $slips->pluck('id')->all() ?: [0])->get()->groupBy('payslip_id');
        $heads = DB::table('hr_payslip_lines as l')->join('hr_payslips as p', 'p.id', '=', 'l.payslip_id')->where('p.run_id', $run->id)
            ->leftJoin('hr_pay_heads as h', 'h.code', '=', 'l.code')->groupBy('l.code', 'l.kind')
            ->selectRaw('l.code, l.kind, min(l.name) AS name, min(COALESCE(h.sort, 9999)) AS s')->orderByRaw("CASE l.kind WHEN 'earning' THEN 0 WHEN 'deduction' THEN 1 ELSE 2 END")->orderBy('s')->get();

        $month = CarbonImmutable::parse($run->period)->format('F Y');
        $cols = array_merge([6, 26, 16, 14, 8, 8], array_fill(0, $heads->count(), 12), [13, 13, 13, 13, 22, 13, 18]);
        $x = new SimpleXlsx('Salary ' . CarbonImmutable::parse($run->period)->format('Y-m'), $cols);
        $x->row(['Salary register – ' . $month . ' (' . strtoupper($run->status) . ')'], 'title');
        $x->row([]);
        $x->header(array_merge(['Code', 'Employee', 'Position', 'Department', 'Paid days', 'LOP'], $heads->pluck('name')->all(),
            ['Gross', 'Deductions', 'Net pay', 'Cost to company', 'Bank account', 'IFSC', 'Bank']));
        foreach ($slips as $s) {
            $snap = (array) json_decode((string) $s->snapshot, true);
            $mine = ($lines[$s->id] ?? collect())->keyBy('code');
            $row = [$snap['code'] ?? '', $snap['name'] ?? '', $snap['position'] ?? '', $snap['department'] ?? '', (float) $s->paid_days, (float) $s->lop_days];
            foreach ($heads as $h) {
                $row[] = isset($mine[$h->code]) ? (float) $mine[$h->code]->amount : null;
            }
            $acct = Sensitive::decrypt($s->bank_account_enc);
            $row = array_merge($row, [(float) $s->gross, (float) $s->total_deductions, (float) $s->net_pay, (float) $s->employer_cost,
                $full ? $acct : Sensitive::mask($acct), $s->bank_ifsc, $s->bank_name]);
            $x->row($row, array_merge(['cell', 'cell', 'cell', 'cell', 'num', 'num'], array_fill(0, $heads->count(), 'money'), ['money', 'money', 'money_total', 'money', 'cell', 'cell', 'cell']));
        }
        $x->row(array_merge(['', 'TOTAL', '', '', '', ''], $heads->map(fn ($h) => (float) DB::table('hr_payslip_lines as l')->join('hr_payslips as p', 'p.id', '=', 'l.payslip_id')
            ->where('p.run_id', $run->id)->where('l.code', $h->code)->sum('l.amount'))->all(),
            [(float) $slips->sum('gross'), (float) $slips->sum('total_deductions'), (float) $slips->sum('net_pay'), (float) $slips->sum('employer_cost')]), 'money_total');
        $tmp = tempnam(sys_get_temp_dir(), 'pay') . '.xlsx';
        $x->save($tmp);

        return response()->download($tmp, 'Salary_register_' . CarbonImmutable::parse($run->period)->format('Y-m') . '.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ])->deleteFileAfterSend();
    }

    private function run(string $uuid): object
    {
        $r = DB::table('hr_payroll_runs')->where('uuid', $uuid)->first();
        abort_if($r === null, 404);

        return $r;
    }

    /** @param array{calculated: int, skipped: list<string>} $r */
    private function message(array $r): string
    {
        return "{$r['calculated']} payslip(s) calculated." . ($r['skipped'] ? ' Without a salary structure (not paid): ' . implode(', ', array_slice($r['skipped'], 0, 10)) . (count($r['skipped']) > 10 ? ' …' : '') . '.' : '');
    }
}
