<?php

declare(strict_types=1);

namespace Modules\Hr\Http\Controllers;

use App\Core\Support\Attachments;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Hr\Services\LeaveService;
use Modules\Hr\Support\HrAccess;
use Modules\Hr\Support\HrSettings;

/** Leave requests (approval by the people the employee reports to, or HR), balances, adjustments, year closing, encashment. */
final class LeaveController extends HrController
{
    public function __construct(private readonly LeaveService $leave)
    {
    }

    public function index(Request $request): Response
    {
        $u = $request->user();
        $all = $u->can('hr.leave.view');
        $team = HrAccess::team($u);
        abort_unless($all || $team !== [], 403);

        $f = $request->validate([
            'status' => ['nullable', Rule::in(['pending', 'approved', 'rejected', 'cancelled', 'all'])],
            'employee' => ['nullable', 'integer'],
            'type' => ['nullable', 'integer'],
            'department' => ['nullable', 'integer'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'year' => ['nullable', 'integer', 'min:2000', 'max:2100'],
            'tab' => ['nullable', Rule::in(['requests', 'balances'])],
        ]);
        $tab = $f['tab'] ?? 'requests';
        $status = $f['status'] ?? 'pending';
        $year = (int) ($f['year'] ?? CarbonImmutable::now(HrSettings::tz())->year);

        $requests = DB::table('hr_leave_requests as r')->join('hr_employees as e', 'e.id', '=', 'r.employee_id')
            ->join('hr_leave_types as t', 't.id', '=', 'r.leave_type_id')->leftJoin('users as u', 'u.id', '=', 'r.decided_by')
            ->leftJoin('files as fi', 'fi.id', '=', 'r.file_id')
            ->when(! $all, fn ($q) => $q->whereIn('r.employee_id', $team))
            ->when($status !== 'all', fn ($q) => $q->where('r.status', $status))
            ->when($f['employee'] ?? null, fn ($q, $v) => $q->where('r.employee_id', $v))
            ->when($f['type'] ?? null, fn ($q, $v) => $q->where('r.leave_type_id', $v))
            ->when($f['department'] ?? null, fn ($q, $v) => $q->where('e.department_id', $v))
            ->when($f['from'] ?? null, fn ($q, $v) => $q->where('r.date_to', '>=', $v))
            ->when($f['to'] ?? null, fn ($q, $v) => $q->where('r.date_from', '<=', $v))
            ->orderByRaw("r.status = 'pending' DESC")->orderByDesc('r.date_from')->limit(500)
            ->get(['r.uuid', 'r.number', 'r.date_from', 'r.date_to', 'r.half_start', 'r.half_end', 'r.days', 'r.reason', 'r.status', 'r.created_at', 'r.decision_note', 'r.decided_at',
                'e.id as employee_id', 'e.uuid as employee_uuid', 'e.code', 'e.name', 't.code as type_code', 't.name as type', 't.color', 't.is_paid', 'u.name as decided_by', 'fi.uuid as file']);
        $teamSet = array_flip($team);
        $requests->each(function ($r) use ($u, $teamSet) {
            $r->can_decide = $r->status === 'pending' && ($u->can('hr.leave.approve') || isset($teamSet[$r->employee_id]));
        });

        $balances = [];
        $types = DB::table('hr_leave_types')->where('is_active', true)->orderBy('sort')->get(['id', 'code', 'name', 'color', 'encashable', 'is_paid']);
        if ($tab === 'balances') {
            $this->leave->ensureAccruals($year);
            $emps = DB::table('hr_employees')->when(! $all, fn ($q) => $q->whereIn('id', $team))
                ->where(fn ($q) => $q->where('status', 'active')->orWhereRaw('extract(year FROM exit_date) >= ?', [$year]))
                ->when($f['department'] ?? null, fn ($q, $v) => $q->where('department_id', $v))->orderBy('name')->get(['id', 'uuid', 'code', 'name']);
            $sums = DB::table('hr_leave_ledger')->where('year', $year)->whereIn('employee_id', $emps->pluck('id')->all() ?: [0])
                ->groupBy('employee_id', 'leave_type_id', 'kind')->selectRaw('employee_id, leave_type_id, kind, sum(days) AS d')->get();
            $pending = DB::table('hr_leave_requests')->where('status', 'pending')->whereRaw('extract(year FROM date_from) = ?', [$year])
                ->groupBy('employee_id', 'leave_type_id')->selectRaw('employee_id, leave_type_id, sum(days) AS d')->get();
            foreach ($emps as $e) {
                $cells = [];
                foreach ($types as $t) {
                    $mine = $sums->where('employee_id', $e->id)->where('leave_type_id', $t->id);
                    $cells[$t->id] = [
                        'balance' => round((float) $mine->sum('d'), 2),
                        'taken' => round(-(float) $mine->where('kind', 'taken')->sum('d'), 2),
                        'pending' => round((float) $pending->where('employee_id', $e->id)->where('leave_type_id', $t->id)->sum('d'), 2),
                    ];
                }
                $balances[] = ['id' => $e->id, 'uuid' => $e->uuid, 'code' => $e->code, 'name' => $e->name, 'cells' => $cells];
            }
        }

        return Inertia::render('hr/Leave', [
            'tab' => $tab,
            'requests' => $requests,
            'balances' => $balances,
            'types' => $types,
            'year' => $year,
            'filters' => ['status' => $status, 'employee' => $f['employee'] ?? null, 'type' => $f['type'] ?? null, 'department' => $f['department'] ?? null,
                'from' => $f['from'] ?? null, 'to' => $f['to'] ?? null],
            'options' => $this->options(),
            'can' => ['all' => $all, 'manage' => $u->can('hr.leave.manage'), 'approveAll' => $u->can('hr.leave.approve')],
        ]);
    }

    /** Number of days for the form (JSON). */
    public function preview(Request $request): JsonResponse
    {
        $d = $request->validate([
            'employee' => ['nullable', 'integer'], 'leave_type_id' => ['required', 'integer'], 'date_from' => ['required', 'date'], 'date_to' => ['required', 'date'],
            'half_start' => ['boolean'], 'half_end' => ['boolean'],
        ]);
        $me = HrAccess::employee($request->user());
        $employeeId = (int) ($d['employee'] ?? $me?->id ?? 0);
        abort_unless($employeeId > 0 && ($me && $employeeId === (int) $me->id || $request->user()->can('hr.leave.manage') || HrAccess::approves($request->user(), $employeeId, 'hr.leave.view')), 403);
        try {
            $calc = $this->leave->compute($employeeId, $this->leave->type((int) $d['leave_type_id']), $d['date_from'], $d['date_to'], (bool) ($d['half_start'] ?? false), (bool) ($d['half_end'] ?? false));
        } catch (ValidationException $e) {
            return response()->json(['days' => null, 'error' => collect($e->errors())->flatten()->first()]);
        }

        return response()->json(['days' => $calc['days'], 'error' => null]);
    }

    /** HR enters a leave for an employee (approved at once, or pending). */
    public function store(Request $request): RedirectResponse
    {
        $d = $this->validated($request) + $request->validate(['employee_id' => ['required', 'integer', 'exists:hr_employees,id'], 'approve' => ['boolean']]);
        $employee = DB::table('hr_employees')->where('id', $d['employee_id'])->first();
        $id = $this->create($request, $employee, $d, checkRules: false);
        if (! empty($d['approve'])) {
            $this->guardWrite(fn () => $this->leave->approve(DB::table('hr_leave_requests')->where('id', $id)->first(), $this->userId($request), 'Entered by HR'));
        }

        return back()->with('success', 'Leave saved.');
    }

    public function approve(Request $request, string $uuid): RedirectResponse
    {
        $r = $this->request($uuid);
        $this->authorizeDecision($request, $r);
        $note = $request->validate(['note' => ['nullable', 'string', 'max:500']])['note'] ?? null;
        $this->guardWrite(fn () => $this->leave->approve($r, $this->userId($request), $note));

        return back()->with('success', "{$r->number} approved.");
    }

    public function reject(Request $request, string $uuid): RedirectResponse
    {
        $r = $this->request($uuid);
        $this->authorizeDecision($request, $r);
        $note = $request->validate(['note' => ['required', 'string', 'max:500']])['note'];
        $this->guardWrite(fn () => $this->leave->close($r, 'rejected', $this->userId($request), $note));

        return back()->with('success', "{$r->number} rejected.");
    }

    /** Cancel: the employee (pending, or approved and not started yet), HR (always). */
    public function cancel(Request $request, string $uuid): RedirectResponse
    {
        $r = $this->request($uuid);
        abort_if(in_array($r->status, ['rejected', 'cancelled'], true), 422, 'Already closed.');
        $me = HrAccess::employee($request->user());
        $own = $me && (int) $me->id === (int) $r->employee_id;
        $today = CarbonImmutable::now(HrSettings::tz())->toDateString();
        abort_unless($request->user()->can('hr.leave.manage') || ($own && ($r->status === 'pending' || $r->date_from > $today)), 403);
        $note = $request->validate(['note' => ['nullable', 'string', 'max:500']])['note'] ?? null;
        $this->guardWrite(fn () => $this->leave->close($r, 'cancelled', $this->userId($request), $note ?: ($own ? 'Cancelled by the employee' : 'Cancelled by HR')));

        return back()->with('success', "{$r->number} cancelled.");
    }

    public function adjust(Request $request): RedirectResponse
    {
        $d = $request->validate([
            'employee_id' => ['required', 'integer', 'exists:hr_employees,id'],
            'leave_type_id' => ['required', 'integer', 'exists:hr_leave_types,id'],
            'year' => ['required', 'integer', 'min:2000', 'max:2100'],
            'days' => ['required', 'numeric', 'not_in:0', 'min:-366', 'max:366'],
            'kind' => ['required', Rule::in(['opening', 'adjustment'])],
            'note' => ['required', 'string', 'max:300'],
        ]);
        DB::table('hr_leave_ledger')->insert($d + ['created_by' => $this->userId($request)]);

        return back()->with('success', 'Balance changed.');
    }

    public function closeYear(Request $request): RedirectResponse
    {
        $year = (int) $request->validate(['year' => ['required', 'integer', 'min:2000', 'max:2100']])['year'];
        $r = $this->guardWrite(fn () => $this->leave->closeYear($year, $this->userId($request)));

        return back()->with('success', "Leave year {$year} closed: {$r['carried']} balance(s) carried forward, {$r['lapsed']} lapsed (fully or partly).");
    }

    public function encash(Request $request): RedirectResponse
    {
        $d = $request->validate([
            'employee_id' => ['required', 'integer', 'exists:hr_employees,id'],
            'leave_type_id' => ['required', 'integer', 'exists:hr_leave_types,id'],
            'year' => ['required', 'integer', 'min:2000', 'max:2100'],
            'days' => ['required', 'numeric', 'gt:0', 'max:366'],
            'month' => ['required', 'date_format:Y-m'],
            'note' => ['nullable', 'string', 'max:300'],
        ]);
        $period = $d['month'] . '-01';
        if (DB::table('hr_payroll_runs')->where('period', $period)->where('status', '<>', 'draft')->exists()) {
            throw ValidationException::withMessages(['month' => 'The payroll of this month is already locked.']);
        }
        $this->guardWrite(fn () => $this->leave->encash((int) $d['employee_id'], $this->leave->type((int) $d['leave_type_id']), (int) $d['year'], (float) $d['days'], $period, $this->userId($request), $d['note'] ?? null));

        return back()->with('success', 'Encashment saved – it is paid with the payroll of ' . CarbonImmutable::parse($period)->format('F Y') . ' (recalculate that month).');
    }

    // ------------------------------------------------------------------ shared with My HR

    /** @return array<string, mixed> */
    public function validated(Request $request): array
    {
        return $request->validate([
            'leave_type_id' => ['required', 'integer', 'exists:hr_leave_types,id'],
            'date_from' => ['required', 'date'],
            'date_to' => ['required', 'date', 'after_or_equal:date_from'],
            'half_start' => ['boolean'],
            'half_end' => ['boolean'],
            'reason' => ['nullable', 'string', 'max:1000'],
            'file' => ['nullable', 'file', 'max:' . Attachments::MAX_KB],
        ]);
    }

    public function create(Request $request, object $employee, array $d, bool $checkRules): int
    {
        $type = $this->leave->type((int) $d['leave_type_id']);
        $calc = $this->leave->compute((int) $employee->id, $type, $d['date_from'], $d['date_to'], (bool) ($d['half_start'] ?? false), (bool) ($d['half_end'] ?? false));
        $this->leave->validate($employee, $type, $calc, $d['date_from'], $d['date_to'], null, $checkRules);
        if ($checkRules && $type->document_after_days !== null && $calc['days'] > (float) $type->document_after_days && ! $request->hasFile('file')) {
            throw ValidationException::withMessages(['file' => "{$type->name} longer than {$type->document_after_days} day(s) needs a document (e.g. medical certificate)."]);
        }
        if ($checkRules && trim((string) ($d['reason'] ?? '')) === '') {
            throw ValidationException::withMessages(['reason' => 'Write the reason.']);
        }

        return $this->guardWrite(function () use ($request, $employee, $type, $calc, $d): int {
            $fileId = $request->hasFile('file') ? Attachments::store($request->file('file'), 'hr/leave', $this->userId($request)) : null;

            return (int) DB::table('hr_leave_requests')->insertGetId([
                'employee_id' => $employee->id, 'leave_type_id' => $type->id, 'date_from' => $d['date_from'], 'date_to' => $d['date_to'],
                'half_start' => (bool) ($d['half_start'] ?? false), 'half_end' => (bool) ($d['half_end'] ?? false), 'days' => $calc['days'],
                'reason' => $d['reason'] ?? null, 'file_id' => $fileId, 'created_by' => $this->userId($request),
            ]);
        });
    }

    private function request(string $uuid): object
    {
        $r = DB::table('hr_leave_requests')->where('uuid', $uuid)->first();
        abort_if($r === null, 404);

        return $r;
    }

    private function authorizeDecision(Request $request, object $r): void
    {
        abort_unless($r->status === 'pending', 422, 'This request is not waiting for a decision.');
        $me = HrAccess::employee($request->user());
        if ($me && (int) $me->id === (int) $r->employee_id && ! $request->user()->can('hr.leave.manage')) {
            abort(403, 'You cannot decide on your own leave.');
        }
        abort_unless(HrAccess::approves($request->user(), (int) $r->employee_id, 'hr.leave.approve'), 403);
    }
}
