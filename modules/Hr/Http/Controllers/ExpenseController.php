<?php

declare(strict_types=1);

namespace Modules\Hr\Http\Controllers;

use App\Core\Support\Attachments;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Hr\Support\HrAccess;
use Modules\Hr\Support\HrSettings;

/** Reimbursement of expenses: claims of all employees (HR / payroll) or of the team (approvers). */
final class ExpenseController extends HrController
{
    public function index(Request $request): Response
    {
        $u = $request->user();
        $all = $u->can('hr.expense.view');
        $team = HrAccess::team($u);
        abort_unless($all || $team !== [], 403);
        $f = $request->validate([
            'status' => ['nullable', Rule::in(['submitted', 'approved', 'rejected', 'paid', 'cancelled', 'all'])],
            'employee' => ['nullable', 'integer'], 'category' => ['nullable', 'integer'], 'month' => ['nullable', 'date_format:Y-m'],
            'q' => ['nullable', 'string', 'max:100'],
        ]);
        $status = $f['status'] ?? 'submitted';
        $rows = $this->query()
            ->when(! $all, fn ($q) => $q->whereIn('c.employee_id', $team))
            ->when($status !== 'all', fn ($q) => $q->where('c.status', $status))
            ->when($f['employee'] ?? null, fn ($q, $v) => $q->where('c.employee_id', $v))
            ->when($f['category'] ?? null, fn ($q, $v) => $q->where('c.category_id', $v))
            ->when($f['month'] ?? null, fn ($q, $v) => $q->whereRaw("to_char(c.expense_date, 'YYYY-MM') = ?", [$v]))
            ->when(trim((string) ($f['q'] ?? '')) !== '', fn ($q) => $q->where(fn ($w) => $w->whereRaw('lower(c.description) LIKE ?', ['%' . mb_strtolower(trim($f['q'])) . '%'])
                ->orWhereRaw('lower(c.number) LIKE ?', ['%' . mb_strtolower(trim($f['q'])) . '%'])))
            ->orderByRaw("c.status = 'submitted' DESC")->orderByDesc('c.expense_date')->limit(500)->get();
        $teamSet = array_flip($team);
        $selfOk = (bool) HrSettings::get('expense.self_approval');
        $me = HrAccess::employee($u);
        foreach ($rows as $r) {
            $r->files = $this->files((int) $r->id);
            $own = $me && (int) $me->id === (int) $r->employee_id;
            $r->can_decide = $r->status === 'submitted' && ($u->can('hr.expense.manage') || isset($teamSet[$r->employee_id])) && (! $own || $selfOk);
        }
        $totals = $this->query(false)->when(! $all, fn ($q) => $q->whereIn('c.employee_id', $team))
            ->when($f['month'] ?? null, fn ($q, $v) => $q->whereRaw("to_char(c.expense_date, 'YYYY-MM') = ?", [$v]))
            ->groupBy('c.status')->selectRaw('c.status, count(*) AS n, sum(COALESCE(c.approved_amount, c.amount)) AS amount')->get();

        return Inertia::render('hr/Expenses', [
            'rows' => $rows,
            'totals' => $totals,
            'filters' => ['status' => $status, 'employee' => $f['employee'] ?? null, 'category' => $f['category'] ?? null, 'month' => $f['month'] ?? null, 'q' => $f['q'] ?? ''],
            'categories' => DB::table('hr_expense_categories')->orderBy('sort')->get(['id', 'name', 'is_active', 'max_per_claim', 'monthly_limit', 'requires_receipt']),
            'options' => $this->options(),
            'thisMonth' => CarbonImmutable::now(HrSettings::tz())->format('Y-m'),
            'can' => ['manage' => $u->can('hr.expense.manage')],
        ]);
    }

    public function approve(Request $request, string $uuid): RedirectResponse
    {
        $c = $this->claim($uuid);
        $this->authorizeDecision($request, $c);
        $d = $request->validate([
            'approved_amount' => ['required', 'numeric', 'min:0', 'max:' . $c->amount],
            'pay_via' => ['required', Rule::in(['payroll', 'direct'])],
            'payroll_month' => ['nullable', 'required_if:pay_via,payroll', 'date_format:Y-m'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);
        $period = $d['pay_via'] === 'payroll' ? $d['payroll_month'] . '-01' : null;
        if ($period && DB::table('hr_payroll_runs')->where('period', $period)->where('status', '<>', 'draft')->exists()) {
            throw ValidationException::withMessages(['payroll_month' => 'The payroll of this month is already locked – choose the next month.']);
        }
        $this->guardWrite(fn () => DB::table('hr_expense_claims')->where('id', $c->id)->update([
            'status' => 'approved', 'approved_amount' => $d['approved_amount'], 'pay_via' => $d['pay_via'], 'payroll_month' => $period,
            'decided_by' => $this->userId($request), 'decided_at' => now(), 'decision_note' => $d['note'] ?? null,
        ]));

        return back()->with('success', "{$c->number} approved" . ($period ? ' – paid with the salary of ' . CarbonImmutable::parse($period)->format('F Y') . '.' : '.'));
    }

    public function reject(Request $request, string $uuid): RedirectResponse
    {
        $c = $this->claim($uuid);
        $this->authorizeDecision($request, $c);
        $note = $request->validate(['note' => ['required', 'string', 'max:500']])['note'];
        DB::table('hr_expense_claims')->where('id', $c->id)->update(['status' => 'rejected', 'decided_by' => $this->userId($request), 'decided_at' => now(), 'decision_note' => $note]);

        return back()->with('success', "{$c->number} rejected.");
    }

    /** Paid outside the payroll (cash / bank transfer). */
    public function paid(Request $request, string $uuid): RedirectResponse
    {
        $c = $this->claim($uuid);
        abort_unless($c->status === 'approved', 422, 'Only approved claims can be paid.');
        $note = $request->validate(['note' => ['nullable', 'string', 'max:300']])['note'] ?? null;
        DB::table('hr_expense_claims')->where('id', $c->id)->update(['status' => 'paid', 'pay_via' => 'direct', 'payroll_month' => null, 'paid_at' => now(), 'paid_note' => $note ?: 'Paid directly']);

        return back()->with('success', "{$c->number} marked as paid.");
    }

    // ------------------------------------------------------------------ shared with My HR

    public function query(bool $columns = true)
    {
        $q = DB::table('hr_expense_claims as c')->join('hr_employees as e', 'e.id', '=', 'c.employee_id')
            ->join('hr_expense_categories as k', 'k.id', '=', 'c.category_id')->leftJoin('users as u', 'u.id', '=', 'c.decided_by');

        return ! $columns ? $q : $q->select(['c.id', 'c.uuid', 'c.number', 'c.employee_id', 'c.expense_date', 'c.amount', 'c.approved_amount', 'c.description', 'c.status', 'c.pay_via',
                'c.payroll_month', 'c.paid_at', 'c.paid_note', 'c.decision_note', 'c.decided_at', 'c.created_at', 'e.uuid as employee_uuid', 'e.code', 'e.name',
                'k.name as category', 'u.name as decided_by']);
    }

    /** @return list<array<string, mixed>> */
    public function files(int $claimId): array
    {
        return Attachments::list('hr_expense_files', 'claim_id', $claimId);
    }

    /** Checks of a new claim (category limits, receipt). */
    public function check(Request $request, object $employee, array $d): void
    {
        $cat = DB::table('hr_expense_categories')->where('id', $d['category_id'])->first();
        if (! $cat || ! $cat->is_active) {
            throw ValidationException::withMessages(['category_id' => 'Choose an active category.']);
        }
        if ($cat->max_per_claim !== null && (float) $d['amount'] > (float) $cat->max_per_claim) {
            throw ValidationException::withMessages(['amount' => "{$cat->name}: at most " . number_format((float) $cat->max_per_claim, 2) . ' per claim.']);
        }
        if ($cat->monthly_limit !== null) {
            $month = substr((string) $d['expense_date'], 0, 7);
            $used = (float) DB::table('hr_expense_claims')->where('employee_id', $employee->id)->where('category_id', $cat->id)
                ->whereIn('status', ['submitted', 'approved', 'paid'])->whereRaw("to_char(expense_date, 'YYYY-MM') = ?", [$month])
                ->sum(DB::raw('COALESCE(approved_amount, amount)'));
            if ($used + (float) $d['amount'] > (float) $cat->monthly_limit + 0.001) {
                throw ValidationException::withMessages(['amount' => "{$cat->name}: monthly limit " . number_format((float) $cat->monthly_limit, 2) . ', already claimed ' . number_format($used, 2) . '.']);
            }
        }
        if ($cat->requires_receipt && ! $request->hasFile('files')) {
            throw ValidationException::withMessages(['files' => 'Attach the receipt / bill.']);
        }
        if ($d['expense_date'] > CarbonImmutable::now(HrSettings::tz())->toDateString()) {
            throw ValidationException::withMessages(['expense_date' => 'The date is in the future.']);
        }
    }

    private function claim(string $uuid): object
    {
        $c = DB::table('hr_expense_claims')->where('uuid', $uuid)->first();
        abort_if($c === null, 404);

        return $c;
    }

    private function authorizeDecision(Request $request, object $c): void
    {
        abort_unless($c->status === 'submitted', 422, 'This claim is not waiting for a decision.');
        $me = HrAccess::employee($request->user());
        if ($me && (int) $me->id === (int) $c->employee_id && ! HrSettings::get('expense.self_approval')) {
            abort(403, 'You cannot approve your own claim.');
        }
        abort_unless(HrAccess::approves($request->user(), (int) $c->employee_id, 'hr.expense.manage'), 403);
    }
}
