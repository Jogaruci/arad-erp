<?php

declare(strict_types=1);

namespace Modules\Hr\Http\Controllers;

use App\Core\Support\Attachments;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Hr\Services\AttendanceService;
use Modules\Hr\Services\LeaveService;
use Modules\Hr\Support\HrAccess;
use Modules\Hr\Support\HrSettings;
use Modules\Hr\Support\Sensitive;

/** "My HR": the employee's own panel – profile, attendance (check in / out), leave, payslips, expenses, policies, and the team to approve. */
final class MeController extends HrController
{
    public const TABS = ['overview', 'leave', 'attendance', 'payslips', 'expenses', 'policies', 'team'];

    public function __construct(private readonly LeaveService $leave, private readonly AttendanceService $attendance)
    {
    }

    public function index(Request $request): Response
    {
        $u = $request->user();
        $e = HrAccess::employee($u);
        $tab = in_array($request->query('tab'), self::TABS, true) ? (string) $request->query('tab') : 'overview';
        $tz = HrSettings::tz();
        $today = CarbonImmutable::now($tz);
        $team = HrAccess::team($u);
        $props = [
            'tab' => $tab,
            'linked' => $e !== null,
            'can' => [
                'payslips' => $u->can('hr.self.payslip'),
                'expenses' => $u->can('hr.self.expense'),
                'punch' => (bool) HrSettings::get('attendance.web'),
                'location' => (string) HrSettings::get('attendance.web_location'),
                'team' => $team !== [],
            ],
            'approvals' => $team === [] ? 0 : DB::table('hr_leave_requests')->whereIn('employee_id', $team)->where('status', 'pending')->count()
                + DB::table('hr_expense_claims')->whereIn('employee_id', $team)->where('status', 'submitted')->count(),
        ];
        if ($e === null) {
            return Inertia::render('hr/Me', $props + ['me' => null]);
        }

        $props['me'] = [
            'uuid' => $e->uuid, 'code' => $e->code, 'name' => $e->name, 'first_name' => $e->first_name,
            'position' => $e->position_id ? DB::table('hr_positions')->where('id', $e->position_id)->value('name') : null,
            'department' => $e->department_id ? DB::table('hr_departments')->where('id', $e->department_id)->value('name') : null,
            'manager' => $e->manager_id ? DB::table('hr_employees')->where('id', $e->manager_id)->value('name') : null,
            'approvers' => HrAccess::approverNames((int) $e->id),
            'join_date' => $e->join_date, 'birth_date' => $e->birth_date, 'phone' => $e->phone, 'alt_phone' => $e->alt_phone, 'email' => $e->email,
            'personal_email' => $e->personal_email, 'address_current' => $e->address_current, 'address_permanent' => $e->address_permanent,
            'emergency_name' => $e->emergency_name, 'emergency_relation' => $e->emergency_relation, 'emergency_phone' => $e->emergency_phone,
            'blood_group' => $e->blood_group, 'bank_name' => $e->bank_name, 'bank_account' => Sensitive::show($e->bank_account_enc, false),
            'pan' => Sensitive::show($e->pan_enc, false), 'uan' => $e->uan, 'photo' => $e->photo_file_id !== null,
            'avatar' => $e->avatar_file_id ? DB::table('files')->where('id', $e->avatar_file_id)->value('uuid') : null,
            'business_card' => $u->can('hr.self.view') && DB::table('hr_card_designs')->where('kind', 'business_card')->exists(),
            'app' => (bool) HrSettings::get('attendance.mobile'),
            'devices' => AttendAppController::devices((int) $e->id),
        ];
        $year = (int) ($request->query('year') ?: $today->year);

        if (in_array($tab, ['overview', 'leave'], true)) {
            $props['balances'] = $this->leave->balances((int) $e->id, $year);
            $props['year'] = $year;
            $props['requests'] = DB::table('hr_leave_requests as r')->join('hr_leave_types as t', 't.id', '=', 'r.leave_type_id')
                ->leftJoin('users as u', 'u.id', '=', 'r.decided_by')->where('r.employee_id', $e->id)
                ->orderByDesc('r.date_from')->limit($tab === 'overview' ? 5 : 200)
                ->get(['r.uuid', 'r.number', 'r.date_from', 'r.date_to', 'r.half_start', 'r.half_end', 'r.days', 'r.reason', 'r.status', 'r.decision_note', 'r.created_at',
                    't.code', 't.name as type', 't.color', 'u.name as decided_by']);
            $props['holidays'] = DB::table('hr_holidays')->where('date', '>=', $today->toDateString())->orderBy('date')->limit($tab === 'overview' ? 4 : 30)->get(['date', 'name', 'kind']);
            $props['types'] = DB::table('hr_leave_types')->where('is_active', true)
                ->when($e->gender, fn ($q) => $q->where(fn ($w) => $w->whereNull('gender')->orWhere('gender', $e->gender)))
                ->orderBy('sort')->get(['id', 'code', 'name', 'half_day', 'document_after_days', 'min_notice_days', 'max_days', 'is_paid', 'sandwich']);
        }
        if (in_array($tab, ['overview', 'attendance'], true)) {
            $month = $this->month($request->query('month'));
            $props['month'] = substr($month, 0, 7);
            $props['days'] = $this->attendance->days($e, $tab === 'overview' ? $today->toDateString() : $month,
                $tab === 'overview' ? $today->toDateString() : CarbonImmutable::parse($month)->endOfMonth()->toDateString());
            $props['todayPunches'] = $this->attendance->punchesOn((int) $e->id, $today->toDateString())
                ->map(fn ($p) => CarbonImmutable::parse($p->at)->setTimezone($tz)->format('H:i'))->values();
            $shift = app(\Modules\Hr\Services\HrCalendar::class)->shiftFor((int) $e->id, $today->toDateString());
            $props['shift'] = $shift ? ['name' => $shift->name, 'start' => substr((string) $shift->start_time, 0, 5), 'end' => substr((string) $shift->end_time, 0, 5)] : null;
            $props['today'] = $today->toDateString();
        }
        if ($tab === 'payslips' && $u->can('hr.self.payslip')) {
            $props['payslips'] = DB::table('hr_payslips as p')->join('hr_payroll_runs as r', 'r.id', '=', 'p.run_id')->where('p.employee_id', $e->id)
                ->whereIn('r.status', ['locked', 'paid'])->orderByDesc('r.period')
                ->get(['p.uuid', 'r.period', 'r.status', 'p.paid_days', 'p.lop_days', 'p.gross', 'p.total_deductions', 'p.net_pay']);
        }
        if ($tab === 'expenses') {
            $q = trim((string) $request->query('q', ''));
            $status = (string) $request->query('status', '');
            $props['claims'] = app(ExpenseController::class)->query()->where('c.employee_id', $e->id)
                ->when($q !== '', fn ($w) => $w->where(fn ($x) => $x->whereRaw('lower(c.description) LIKE ?', ['%' . mb_strtolower($q) . '%'])->orWhereRaw('lower(c.number) LIKE ?', ['%' . mb_strtolower($q) . '%'])
                    ->orWhereRaw('lower(k.name) LIKE ?', ['%' . mb_strtolower($q) . '%'])))
                ->when(in_array($status, ['submitted', 'approved', 'rejected', 'paid', 'cancelled'], true), fn ($w) => $w->where('c.status', $status))
                ->when($request->query('year'), fn ($w, $y) => $w->whereRaw('extract(year FROM c.expense_date) = ?', [(int) $y]))
                ->orderByDesc('c.expense_date')->limit(500)->get()
                ->each(fn ($c) => $c->files = app(ExpenseController::class)->files((int) $c->id));
            $props['categories'] = DB::table('hr_expense_categories')->where('is_active', true)->orderBy('sort')->get(['id', 'name', 'description', 'max_per_claim', 'monthly_limit', 'requires_receipt']);
            $props['filters'] = ['q' => $q, 'status' => $status, 'year' => $request->query('year')];
        }
        if (in_array($tab, ['policies', 'overview'], true)) {
            $policies = PolicyController::forEmployee($e);
            $acks = DB::table('hr_policy_acks')->where('employee_id', $e->id)->pluck('policy_version', 'policy_id');
            foreach ($policies as $p) {
                $p->acknowledged = isset($acks[$p->id]) && (int) $acks[$p->id] === (int) $p->version;
            }
            $props['policies'] = $tab === 'policies' ? $policies : [];
            $props['policiesToAck'] = $policies->filter(fn ($p) => $p->requires_ack && ! $p->acknowledged)->count();
        }
        if ($tab === 'team' && $team !== []) {
            $props['teamLeave'] = DB::table('hr_leave_requests as r')->join('hr_employees as e', 'e.id', '=', 'r.employee_id')
                ->join('hr_leave_types as t', 't.id', '=', 'r.leave_type_id')->leftJoin('files as f', 'f.id', '=', 'r.file_id')
                ->whereIn('r.employee_id', $team)->where(fn ($q) => $q->where('r.status', 'pending')->orWhere('r.date_to', '>=', $today->toDateString()))
                ->whereIn('r.status', ['pending', 'approved'])->orderByRaw("r.status = 'pending' DESC")->orderBy('r.date_from')->limit(200)
                ->get(['r.uuid', 'r.number', 'r.date_from', 'r.date_to', 'r.half_start', 'r.half_end', 'r.days', 'r.reason', 'r.status', 'e.name', 'e.code', 't.code as type_code', 't.name as type', 't.color', 'f.uuid as file']);
            $props['teamClaims'] = app(ExpenseController::class)->query()->whereIn('c.employee_id', $team)->where('c.status', 'submitted')->orderBy('c.expense_date')->limit(200)->get()
                ->each(fn ($c) => $c->files = app(ExpenseController::class)->files((int) $c->id));
            $props['teamToday'] = DB::table('hr_employees')->whereIn('id', $team)->where('status', 'active')->orderBy('name')->get()
                ->map(function ($m) use ($today) {
                    $d = $this->attendance->days($m, $today->toDateString(), $today->toDateString())[$today->toDateString()] ?? null;

                    return ['name' => $m->name, 'code' => $m->code, 'status' => $d['label'] ?? '', 'code_day' => $d['code'] ?? '', 'in' => $d['in'] ?? null, 'out' => $d['out'] ?? null];
                });
            $props['thisMonth'] = $today->format('Y-m');
        }

        return Inertia::render('hr/Me', $props);
    }

    public function updateProfile(Request $request): RedirectResponse
    {
        $e = $this->me($request);
        $d = $request->validate([
            'phone' => ['nullable', 'string', 'max:40'], 'alt_phone' => ['nullable', 'string', 'max:40'], 'personal_email' => ['nullable', 'email', 'max:190'],
            'address_current' => ['nullable', 'string', 'max:2000'], 'emergency_name' => ['nullable', 'string', 'max:190'],
            'emergency_relation' => ['nullable', 'string', 'max:100'], 'emergency_phone' => ['nullable', 'string', 'max:40'],
        ]);
        DB::table('hr_employees')->where('id', $e->id)->update(array_map(fn ($v) => is_string($v) && trim($v) === '' ? null : $v, $d));

        return back()->with('success', 'Your details are saved.');
    }

    public function punch(Request $request): RedirectResponse
    {
        $e = $this->me($request);
        abort_unless((bool) HrSettings::get('attendance.web'), 403, 'Marking attendance in the browser is switched off.');
        $d = $request->validate([
            'latitude' => ['nullable', 'numeric', 'between:-90,90'], 'longitude' => ['nullable', 'numeric', 'between:-180,180'], 'accuracy' => ['nullable', 'numeric', 'min:0'],
        ]);
        $r = $this->attendance->punch((int) $e->id, 'web', [
            'latitude' => isset($d['latitude']) ? (float) $d['latitude'] : null, 'longitude' => isset($d['longitude']) ? (float) $d['longitude'] : null,
            'accuracy' => isset($d['accuracy']) ? (int) round((float) $d['accuracy']) : null,
            'device' => mb_substr((string) $request->userAgent(), 0, 200), 'ip' => $request->ip(),
        ], $this->userId($request));
        if (! $r['accepted']) {
            return back()->with('error', 'Not recorded: ' . $r['reason']);
        }
        $n = $this->attendance->punchesOn((int) $e->id, CarbonImmutable::now(HrSettings::tz())->toDateString())->count();

        return back()->with('success', ($n === 1 ? 'Checked in at ' : 'Checked out at ') . CarbonImmutable::now(HrSettings::tz())->format('H:i')
            . ($r['location'] ? " ({$r['location']}" . ($r['distance'] !== null ? ", {$r['distance']} m" : '') . ')' : '') . '.');
    }

    public function leaveStore(Request $request, LeaveController $leave): RedirectResponse
    {
        $e = $this->me($request);
        $d = $leave->validated($request);
        $leave->create($request, $e, $d, checkRules: true);

        return redirect()->route('hr.me', ['tab' => 'leave'])->with('success', 'Leave request sent to ' . (implode(', ', HrAccess::approverNames((int) $e->id)) ?: 'HR') . '.');
    }

    public function expenseStore(Request $request, ExpenseController $expenses): RedirectResponse
    {
        $e = $this->me($request);
        $d = $request->validate([
            'category_id' => ['required', 'integer', 'exists:hr_expense_categories,id'],
            'expense_date' => ['required', 'date'],
            'amount' => ['required', 'numeric', 'gt:0', 'max:10000000'],
            'description' => ['required', 'string', 'max:1000'],
            'files' => ['nullable', 'array', 'max:10'],
            'files.*' => ['file', 'max:' . Attachments::MAX_KB],
        ]);
        $expenses->check($request, $e, $d);
        $this->guardWrite(function () use ($request, $e, $d): void {
            $id = DB::table('hr_expense_claims')->insertGetId([
                'employee_id' => $e->id, 'category_id' => $d['category_id'], 'expense_date' => $d['expense_date'], 'amount' => $d['amount'],
                'description' => trim($d['description']), 'created_by' => $this->userId($request),
            ]);
            foreach ($request->file('files', []) as $i => $f) {
                DB::table('hr_expense_files')->insert(['claim_id' => $id, 'file_id' => Attachments::store($f, 'hr/expenses', $this->userId($request)), 'sort' => $i]);
            }
        });

        return redirect()->route('hr.me', ['tab' => 'expenses'])->with('success', 'Expense claim sent for approval.');
    }

    public function expenseCancel(Request $request, string $uuid): RedirectResponse
    {
        $e = $this->me($request);
        $n = DB::table('hr_expense_claims')->where('uuid', $uuid)->where('employee_id', $e->id)->where('status', 'submitted')
            ->update(['status' => 'cancelled', 'decision_note' => 'Cancelled by the employee', 'decided_at' => now()]);
        abort_if($n === 0, 422, 'Only a claim waiting for approval can be cancelled.');

        return back()->with('success', 'Claim cancelled.');
    }

    public function acknowledge(Request $request, string $uuid): RedirectResponse
    {
        $e = $this->me($request);
        $p = PolicyController::forEmployee($e)->firstWhere('uuid', $uuid);
        abort_if($p === null, 404);
        DB::table('hr_policy_acks')->upsert([['policy_id' => $p->id, 'employee_id' => $e->id, 'policy_version' => $p->version, 'acknowledged_at' => now()]],
            ['policy_id', 'employee_id'], ['policy_version', 'acknowledged_at']);

        return back()->with('success', 'Thank you – confirmed.');
    }

    public function photo(Request $request): RedirectResponse
    {
        $e = $this->me($request);

        return redirect()->route('hr.employees.photo', $e->uuid);
    }

    /** The picture (photo or drawing) the employee shows to colleagues; HR still sees the official photo too. */
    public function avatar(Request $request): RedirectResponse
    {
        $e = $this->me($request);
        $request->validate(['avatar' => ['required', 'file', 'mimes:jpg,jpeg,png,webp,gif', 'max:5120']]);
        $this->guardWrite(function () use ($e, $request): void {
            $fileId = Attachments::store($request->file('avatar'), 'hr/avatars', $this->userId($request));
            DB::table('hr_employees')->where('id', $e->id)->update(['avatar_file_id' => $fileId]);
        });

        return back()->with('success', 'Your picture is saved. Colleagues now see it instead of the official photo.');
    }

    /** The employee's own business card (default business card design) as PDF. */
    public function businessCard(Request $request): \Symfony\Component\HttpFoundation\Response
    {
        $e = $this->me($request);
        abort_unless(DB::table('hr_card_designs')->where('kind', 'business_card')->exists(), 404, 'HR has not prepared a business card design yet.');
        $design = CardController::defaultDesign('business_card', null);

        return CardController::download($design, \Modules\Hr\Services\CardRenderer::employees([$e->uuid]));
    }

    public function avatarDestroy(Request $request): RedirectResponse
    {
        $e = $this->me($request);
        $this->guardWrite(fn () => DB::table('hr_employees')->where('id', $e->id)->update(['avatar_file_id' => null]));

        return back()->with('success', 'Your picture is removed. Colleagues see the official photo.');
    }
}
