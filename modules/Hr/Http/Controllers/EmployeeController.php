<?php

declare(strict_types=1);

namespace Modules\Hr\Http\Controllers;

use App\Core\Permissions\PermissionService;
use App\Core\Support\Attachments;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Hr\Services\AttendanceService;
use Modules\Hr\Services\LeaveService;
use Modules\Hr\Services\PayrollService;
use Modules\Hr\Support\EmployeeFields;
use Modules\Hr\Support\HrAccess;
use Modules\Hr\Support\HrSettings;
use Modules\Hr\Support\Sensitive;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Employee list, employee page (profile, job, documents, salary, leave, attendance, ERP account, payslips). */
final class EmployeeController extends HrController
{
    public function __construct(
        private readonly LeaveService $leave,
        private readonly AttendanceService $attendance,
        private readonly PayrollService $payroll,
        private readonly PermissionService $permissions,
    ) {
    }

    public function home(Request $request): RedirectResponse
    {
        $u = $request->user();
        foreach ([
            'hr.employee.view' => 'hr.employees.index', 'hr.payroll.view' => 'hr.payroll.index', 'hr.leave.view' => 'hr.leave.index',
            'hr.attendance.view' => 'hr.attendance.index', 'hr.expense.view' => 'hr.expenses.index', 'hr.policy.manage' => 'hr.policies.index',
            'hr.settings.manage' => 'hr.settings.index', 'hr.cards.manage' => 'hr.cards.index',
        ] as $perm => $route) {
            if ($u->can($perm)) {
                return redirect()->route($route);
            }
        }

        abort_unless($u->can('hr.self.view'), 403);

        return redirect()->route('hr.me');
    }

    public function index(Request $request): Response
    {
        $f = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in(['active', 'inactive', 'all'])],
            'department' => ['nullable', 'integer'],
            'position' => ['nullable', 'integer'],
            'group' => ['nullable', 'integer'],
        ]);
        $status = $f['status'] ?? 'active';
        $rows = DB::table('hr_employees as e')
            ->leftJoin('hr_departments as d', 'd.id', '=', 'e.department_id')
            ->leftJoin('hr_positions as p', 'p.id', '=', 'e.position_id')
            ->leftJoin('hr_groups as g', 'g.id', '=', 'e.group_id')
            ->leftJoin('hr_employees as m', 'm.id', '=', 'e.manager_id')
            ->leftJoin('users as u', 'u.id', '=', 'e.user_id')
            ->leftJoin('files as ph', 'ph.id', '=', 'e.avatar_file_id')
            ->leftJoin('files as po', 'po.id', '=', 'e.photo_file_id')
            ->when($status !== 'all', fn ($q) => $q->where('e.status', $status))
            ->when($f['department'] ?? null, fn ($q, $v) => $q->where('e.department_id', $v))
            ->when($f['position'] ?? null, fn ($q, $v) => $q->where('e.position_id', $v))
            ->when($f['group'] ?? null, fn ($q, $v) => $q->where('e.group_id', $v))
            ->when(trim((string) ($f['q'] ?? '')) !== '', function ($q) use ($f) {
                $s = '%' . mb_strtolower(trim($f['q'])) . '%';
                $q->where(fn ($w) => $w->whereRaw('lower(e.name) LIKE ?', [$s])->orWhereRaw('lower(e.code) LIKE ?', [$s])
                    ->orWhereRaw('lower(e.phone) LIKE ?', [$s])->orWhereRaw('lower(e.email) LIKE ?', [$s]));
            })
            ->orderBy('e.name')
            ->get(['e.uuid', 'e.code', 'e.name', 'e.status', 'e.phone', 'e.email', 'e.join_date', 'e.exit_date', 'e.department_id', 'e.position_id', 'e.group_id',
                'd.name as department', 'p.name as position', 'g.name as group', 'm.name as manager', 'u.id as user_id', 'u.email as login',
                DB::raw('COALESCE(ph.uuid, po.uuid) AS photo')]);

        return Inertia::render('hr/Employees', [
            'rows' => $rows,
            'filters' => ['q' => $f['q'] ?? '', 'status' => $status, 'department' => $f['department'] ?? null, 'position' => $f['position'] ?? null, 'group' => $f['group'] ?? null],
            'counts' => DB::table('hr_employees')->groupBy('status')->selectRaw('status, count(*) AS n')->get()->mapWithKeys(fn ($r) => [$r->status => (int) $r->n]),
            'options' => $this->options(false),
            'can' => ['manage' => $request->user()->can('hr.employee.manage'), 'cards' => $request->user()->can('hr.cards.manage')],
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'first_name' => ['required', 'string', 'max:100'],
            'last_name' => ['nullable', 'string', 'max:100'],
            'code' => ['nullable', 'string', 'max:30', 'regex:/^[A-Za-z0-9._\/-]+$/'],
            'department' => ['nullable', 'integer', 'exists:hr_departments,id'],
            'position' => ['nullable', 'integer', 'exists:hr_positions,id'],
            'join_date' => ['nullable', 'date'],
            'phone' => ['nullable', 'string', 'max:40'],
            'email' => ['nullable', 'email', 'max:190'],
        ]);
        $this->uniqueCode($data['code'] ?? null, null);
        $uuid = $this->guardWrite(function () use ($data, $request): string {
            $cols = EmployeeFields::columns($data + ['status' => 'active'], true);
            $id = DB::table('hr_employees')->insertGetId($cols + ['created_by' => $this->userId($request)]);

            return (string) DB::table('hr_employees')->where('id', $id)->value('uuid');
        });

        return redirect()->route('hr.employees.show', $uuid)->with('success', 'Employee added. Fill in the rest of the details.');
    }

    public function show(Request $request, string $uuid): Response
    {
        $e = $this->employeeByUuid($uuid);
        $u = $request->user();
        $full = $u->can('hr.employee.sensitive');
        $year = (int) ($request->query('year') ?: CarbonImmutable::now(HrSettings::tz())->year);
        $month = $this->month($request->query('month'));

        $employee = (array) $e;
        foreach (['pan', 'aadhaar', 'bank_account'] as $s) {
            $employee[$s] = Sensitive::show($e->{$s . '_enc'}, $full);
            unset($employee[$s . '_enc']);
        }
        $employee['custom'] = (array) json_decode((string) $e->custom, true);
        $employee['approvers'] = DB::table('hr_employee_approvers')->where('employee_id', $e->id)->pluck('approver_id')->map(fn ($v) => (int) $v)->all();
        $canOfficial = $u->can('hr.photo.original');
        $employee['photo'] = $canOfficial && $e->photo_file_id ? DB::table('files')->where('id', $e->photo_file_id)->value('uuid') : null;
        $employee['avatar'] = $e->avatar_file_id ? DB::table('files')->where('id', $e->avatar_file_id)->value('uuid') : null;
        $employee['has_photo'] = $e->photo_file_id !== null;
        $employee['can_official_photo'] = $canOfficial;
        $employee['can_cards'] = $u->can('hr.cards.manage');

        $documents = DB::table('hr_employee_files as l')->join('files as f', 'f.id', '=', 'l.file_id')
            ->leftJoin('hr_document_types as t', 't.id', '=', 'l.document_type_id')->leftJoin('users as u', 'u.id', '=', 'l.created_by')
            ->where('l.employee_id', $e->id)->orderBy('t.sort')->orderBy('l.created_at')
            ->get(['f.uuid', 'f.original_name as name', 'f.mime_type as mime', 'f.size_bytes as size', 'l.document_type_id', 't.name as type',
                'l.note', 'l.valid_until', 'l.created_at', 'u.name as by']);

        $salary = null;
        if ($u->can('hr.salary.view')) {
            $revs = DB::table('hr_salaries as s')->leftJoin('users as u', 'u.id', '=', 's.created_by')->where('s.employee_id', $e->id)
                ->orderByDesc('s.effective_from')->get(['s.id', 's.effective_from', 's.note', 's.created_at', 'u.name as by', 's.version']);
            $salary = [
                'revisions' => $revs->map(function ($r) use ($e) {
                    $lines = DB::table('hr_salary_lines')->where('salary_id', $r->id)->get()->keyBy('pay_head_id');
                    $r->lines = $lines->map(fn ($l) => ['pay_head_id' => (int) $l->pay_head_id, 'amount' => $l->amount, 'percent' => $l->percent])->values();
                    $r->preview = $this->payroll->preview($e, ['salary' => $r, 'lines' => $lines]);

                    return $r;
                }),
                'heads' => DB::table('hr_pay_heads')->orderBy('sort')->get(['id', 'code', 'name', 'kind', 'calc', 'percent', 'percent_of', 'prorate', 'is_active']),
            ];
        }

        $user = $e->user_id ? DB::table('users')->where('id', $e->user_id)->first(['id', 'name', 'email', 'backup_email', 'is_active', 'is_super_admin', 'last_login_at']) : null;
        $account = null;
        if ($user) {
            $roles = DB::table('user_role as ur')->join('roles as r', 'r.id', '=', 'ur.role_id')->where('ur.user_id', $user->id)->pluck('r.name')->all();
            $payslipPerm = DB::table('permissions')->where('code', 'hr.self.payslip')->value('id');
            $account = (array) $user + [
                'roles' => $roles,
                'payslips' => in_array('hr.self.payslip', $this->permissions->codesFor(User::find($user->id)), true),
                'payslip_override' => DB::table('user_permission_overrides')->where('user_id', $user->id)->where('permission_id', $payslipPerm)->value('effect'),
                'generated_email' => str_ends_with((string) $user->email, '@employee.invalid'),
                'reset_to' => \App\Core\Security\AccountEmails::for($user),
            ];
        }

        $attendanceDays = $u->can('hr.attendance.view') || $u->can('hr.employee.view')
            ? $this->attendance->days($e, $month, CarbonImmutable::parse($month)->endOfMonth()->toDateString()) : [];

        return Inertia::render('hr/EmployeeShow', [
            'employee' => $employee,
            'documents' => $documents,
            'salary' => $salary,
            'leave' => $u->can('hr.leave.view') || HrAccess::approves($u, (int) $e->id, 'hr.leave.view') ? [
                'year' => $year,
                'balances' => $this->leave->balances((int) $e->id, $year),
                'requests' => DB::table('hr_leave_requests as r')->join('hr_leave_types as t', 't.id', '=', 'r.leave_type_id')
                    ->leftJoin('users as u', 'u.id', '=', 'r.decided_by')->where('r.employee_id', $e->id)->orderByDesc('r.date_from')->limit(100)
                    ->get(['r.uuid', 'r.number', 'r.date_from', 'r.date_to', 'r.days', 'r.status', 'r.reason', 't.code', 't.name as type', 't.color', 'u.name as decided_by', 'r.decision_note']),
                'ledger' => DB::table('hr_leave_ledger as l')->join('hr_leave_types as t', 't.id', '=', 'l.leave_type_id')->leftJoin('users as u', 'u.id', '=', 'l.created_by')
                    ->where('l.employee_id', $e->id)->where('l.year', $year)->whereNotIn('l.kind', ['accrual', 'taken'])->orderBy('l.id')
                    ->get(['l.kind', 'l.days', 'l.note', 'l.period', 'l.created_at', 't.code', 'u.name as by']),
            ] : null,
            'attendance' => ['month' => substr($month, 0, 7), 'days' => $attendanceDays],
            'account' => $account,
            'appDevices' => AttendAppController::devices((int) $e->id),
            'linkableUsers' => $u->can('hr.employee.manage') ? DB::table('users as u')->whereNull('u.deleted_at')
                ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('hr_employees as x')->whereColumn('x.user_id', 'u.id'))
                ->orderBy('u.name')->get(['u.id', 'u.name', 'u.email']) : [],
            'payslips' => $u->can('hr.payroll.view') ? DB::table('hr_payslips as p')->join('hr_payroll_runs as r', 'r.id', '=', 'p.run_id')
                ->where('p.employee_id', $e->id)->orderByDesc('r.period')->get(['p.uuid', 'r.period', 'r.status', 'r.uuid as run', 'p.paid_days', 'p.lop_days', 'p.gross', 'p.total_deductions', 'p.net_pay']) : [],
            'customFields' => HrSettings::get('employee.custom_fields'),
            'options' => $this->options(),
            'fields' => array_map(fn ($f) => $f[0], EmployeeFields::FIELDS),
            'can' => [
                'manage' => $u->can('hr.employee.manage'),
                'sensitive' => $full,
                'salaryManage' => $u->can('hr.salary.manage'),
                'leaveManage' => $u->can('hr.leave.manage'),
                'attendanceManage' => $u->can('hr.attendance.manage'),
                'payslipAccess' => $u->can('hr.payroll.manage') || $u->can('core.role.manage'),
                'resetPassword' => $user !== null && $this->mayResetPassword($request, (int) $user->id),
            ],
        ]);
    }

    public function update(Request $request, string $uuid): RedirectResponse
    {
        $e = $this->employeeByUuid($uuid);
        $data = $request->validate(EmployeeFields::rules((int) $e->id) + ['version' => ['required', 'integer']]);
        $this->uniqueCode($data['code'] ?? null, (int) $e->id);
        $this->uniqueUsername($data['username'] ?? null, (int) $e->id);
        if (($data['nfc_uid'] ?? null) && DB::table('hr_employees')->whereRaw('upper(nfc_uid) = upper(?)', [$data['nfc_uid']])->where('id', '<>', $e->id)->exists()) {
            throw ValidationException::withMessages(['nfc_uid' => 'This NFC card is already given to another employee.']);
        }
        if ($data['status'] === 'inactive' && empty($data['exit_date'])) {
            $data['exit_date'] = $e->exit_date ?: CarbonImmutable::now(HrSettings::tz())->toDateString();
        }
        $custom = $this->custom((array) ($data['custom'] ?? []));

        $this->guardWrite(function () use ($e, $data, $custom, $request): void {
            $cols = EmployeeFields::columns($data, false);
            unset($cols['code']);
            if (! empty($data['code'])) {
                $cols['code'] = trim($data['code']);
            }
            $cols['custom'] = json_encode($custom, JSON_UNESCAPED_UNICODE);
            $this->updateVersioned('hr_employees', (int) $e->id, (int) $data['version'], $cols);

            DB::table('hr_employee_approvers')->where('employee_id', $e->id)->delete();
            foreach (array_unique(array_map('intval', $data['approvers'] ?? [])) as $a) {
                if ($a !== (int) $e->id) {
                    DB::table('hr_employee_approvers')->insert(['employee_id' => $e->id, 'approver_id' => $a]);
                }
            }
            // a former employee cannot log in any more (only an account that is just an employee account)
            if ($data['status'] === 'inactive' && $e->user_id && $this->onlyEmployeeAccount((int) $e->user_id)) {
                DB::table('users')->where('id', $e->user_id)->update(['is_active' => false, 'updated_at' => now()]);
            }
        });

        return back()->with('success', 'Saved.');
    }

    // ------------------------------------------------------------------ photo and documents

    public function photo(Request $request, string $uuid): RedirectResponse
    {
        $e = $this->employeeByUuid($uuid);
        $request->validate(['photo' => ['required', 'file', 'mimes:jpg,jpeg,png,webp', 'max:5120']]);
        $this->guardWrite(function () use ($e, $request): void {
            $fileId = Attachments::store($request->file('photo'), 'hr/photos', $this->userId($request));
            DB::table('hr_employees')->where('id', $e->id)->update(['photo_file_id' => $fileId]);
        });

        return back()->with('success', 'Photo saved.');
    }

    /**
     * The employee's picture. Default (?v=public): the picture the employee chose, else the official photo – what colleagues see.
     * ?v=official: the official photo – HR (hr.photo.original), Admin, Super Admin and the employee. ?v=avatar: only the chosen picture.
     */
    public function photoShow(Request $request, string $uuid): StreamedResponse
    {
        $e = $this->employeeByUuid($uuid);
        $u = $request->user();
        $me = HrAccess::employee($u);
        $self = $me !== null && (int) $me->id === (int) $e->id;
        abort_unless($self || $u->can('hr.employee.view') || $u->can('hr.self.view') || $u->can('hr.photo.original')
            || in_array((int) $e->id, HrAccess::team($u), true), 403);
        $v = (string) $request->query('v', 'public');
        if ($v === 'official') {
            abort_unless($self || $u->can('hr.photo.original'), 403);
            $fileId = $e->photo_file_id;
        } elseif ($v === 'avatar') {
            $fileId = $e->avatar_file_id;
        } else {
            $fileId = $e->avatar_file_id ?: $e->photo_file_id;
        }
        $file = $fileId ? DB::table('files')->where('id', $fileId)->first() : null;
        abort_if($file === null, 404);

        return Attachments::response($file);
    }

    /** HR removes the picture an employee chose (e.g. not suitable); colleagues then see the official photo again. */
    public function avatarDestroy(Request $request, string $uuid): RedirectResponse
    {
        abort_unless($request->user()->can('hr.employee.manage') || $request->user()->can('hr.photo.original'), 403);
        $e = $this->employeeByUuid($uuid);
        $this->guardWrite(fn () => DB::table('hr_employees')->where('id', $e->id)->update(['avatar_file_id' => null]));

        return back()->with('success', 'The chosen picture was removed. Colleagues see the official photo.');
    }

    public function fileStore(Request $request, string $uuid): RedirectResponse
    {
        $e = $this->employeeByUuid($uuid);
        $data = $request->validate([
            'files' => ['required', 'array', 'min:1', 'max:20'],
            'files.*' => ['file', 'max:' . Attachments::MAX_KB],
            'document_type_id' => ['nullable', 'integer', 'exists:hr_document_types,id'],
            'note' => ['nullable', 'string', 'max:500'],
            'valid_until' => ['nullable', 'date'],
        ]);
        $this->guardWrite(function () use ($e, $data, $request): void {
            foreach ($request->file('files') as $i => $file) {
                $fileId = Attachments::store($file, 'hr/documents', $this->userId($request));
                DB::table('hr_employee_files')->insert(['employee_id' => $e->id, 'file_id' => $fileId, 'document_type_id' => $data['document_type_id'] ?? null,
                    'note' => $data['note'] ?? null, 'valid_until' => $data['valid_until'] ?? null, 'sort' => $i, 'created_by' => $this->userId($request)]);
            }
        });

        return back()->with('success', 'Document(s) uploaded.');
    }

    public function fileUpdate(Request $request, string $uuid, string $file): RedirectResponse
    {
        $e = $this->employeeByUuid($uuid);
        $data = $request->validate([
            'document_type_id' => ['nullable', 'integer', 'exists:hr_document_types,id'],
            'note' => ['nullable', 'string', 'max:500'],
            'valid_until' => ['nullable', 'date'],
        ]);
        $fileId = DB::table('files')->where('uuid', $file)->value('id');
        DB::table('hr_employee_files')->where('employee_id', $e->id)->where('file_id', $fileId)->update($data);

        return back();
    }

    public function fileDestroy(string $uuid, string $file): RedirectResponse
    {
        $e = $this->employeeByUuid($uuid);
        $f = DB::table('files')->where('uuid', $file)->first();
        abort_if($f === null, 404);
        $this->guardWrite(function () use ($e, $f): void {
            DB::table('hr_employee_files')->where('employee_id', $e->id)->where('file_id', $f->id)->delete();
            $used = DB::table('hr_employee_files')->where('file_id', $f->id)->exists();
            if (! $used) {
                DB::table('files')->where('id', $f->id)->delete();
                Storage::disk($f->disk)->delete($f->path);
            }
        });

        return back()->with('success', 'Document removed.');
    }

    /** HR documents: HR (employee view), the employee himself. */
    public function fileShow(Request $request, string $file): StreamedResponse
    {
        $f = DB::table('files')->where('uuid', $file)->first();
        abort_if($f === null, 404);
        $owner = DB::table('hr_employee_files')->where('file_id', $f->id)->value('employee_id');
        $claim = DB::table('hr_expense_files as x')->join('hr_expense_claims as c', 'c.id', '=', 'x.claim_id')->where('x.file_id', $f->id)->value('c.employee_id');
        $leave = DB::table('hr_leave_requests')->where('file_id', $f->id)->value('employee_id');
        $policy = DB::table('hr_policies')->where('file_id', $f->id)->where('is_published', true)->exists();
        abort_if($owner === null && $claim === null && $leave === null && ! $policy && ! DB::table('hr_policies')->where('file_id', $f->id)->exists(), 404);

        $u = $request->user();
        $me = HrAccess::employee($u);
        $mine = $me && in_array((int) $me->id, array_map('intval', array_filter([$owner, $claim, $leave])), true);
        $allowed = $mine
            || ($owner !== null && $u->can('hr.employee.view'))
            || ($claim !== null && HrAccess::approves($u, (int) $claim, 'hr.expense.view'))
            || ($leave !== null && HrAccess::approves($u, (int) $leave, 'hr.leave.view'))
            || ($policy && $u->can('hr.self.view'))
            || $u->can('hr.policy.manage') && DB::table('hr_policies')->where('file_id', $f->id)->exists();
        abort_unless($allowed, 403);

        return Attachments::response($f);
    }

    // ------------------------------------------------------------------ ERP account

    public function account(Request $request, string $uuid): RedirectResponse
    {
        $e = $this->employeeByUuid($uuid);
        abort_if($e->user_id !== null, 422, 'This employee already has an account.');
        $data = $request->validate([
            'mode' => ['required', Rule::in(['create', 'link'])],
            'user_id' => ['required_if:mode,link', 'nullable', 'integer', 'exists:users,id'],
            'email' => ['nullable', 'email', 'max:190'],
            'password' => ['nullable', 'string', 'max:100', \Illuminate\Validation\Rules\Password::defaults()],
        ]);
        if ($data['mode'] === 'link') {
            if (DB::table('hr_employees')->where('user_id', $data['user_id'])->exists()) {
                throw ValidationException::withMessages(['user_id' => 'This user is already linked to another employee.']);
            }
            $this->guardWrite(fn () => DB::table('hr_employees')->where('id', $e->id)->update(['user_id' => $data['user_id']]));
            $this->attachEmployeeRole((int) $data['user_id']);
            $this->permissions->flush();

            return back()->with('success', 'User account linked. The employee sees "My HR" after the next login.');
        }

        $email = strtolower(trim((string) ($data['email'] ?? '') ?: ($e->email ?: ($e->personal_email ?: ''))));
        if ($email === '') {
            $email = strtolower((string) preg_replace('/[^A-Za-z0-9._-]/', '', $e->username ?: $e->code)) . '@employee.invalid';   // login with the employee code
        }
        if (DB::table('users')->whereRaw('lower(email) = ?', [$email])->exists()) {
            throw ValidationException::withMessages(['email' => "A user with the e-mail {$email} exists – link that user instead."]);
        }
        $password = $data['password'] ?? $this->password();
        $this->guardWrite(function () use ($e, $email, $password): void {
            $user = User::forceCreate(['name' => $e->name, 'email' => $email, 'password' => Hash::make($password), 'email_verified_at' => now(), 'is_active' => $e->status === 'active']);
            DB::table('hr_employees')->where('id', $e->id)->update(['user_id' => $user->id]);
            $this->attachEmployeeRole((int) $user->id);
        });
        $this->permissions->flush();

        $login = $e->username ?: $e->code;

        return back()->with('success', "Account created. Login: {$login}" . (str_ends_with($email, '@employee.invalid') ? '' : " or {$email}") . ($data['password'] ?? null ? '' : " · password: {$password} (shown only now – write it down)"));
    }

    public function accountPassword(Request $request, string $uuid): RedirectResponse
    {
        $e = $this->employeeByUuid($uuid);
        abort_if($e->user_id === null, 404);
        abort_unless($this->mayResetPassword($request, (int) $e->user_id), 403, 'This account has more rights than an employee account – change its password in Administration → Users.');
        $data = $request->validate(['password' => ['nullable', 'string', 'max:100', \Illuminate\Validation\Rules\Password::defaults()]]);
        $password = $data['password'] ?? $this->password();
        DB::table('users')->where('id', $e->user_id)->update(['password' => Hash::make($password), 'remember_token' => null, 'updated_at' => now()]);

        return back()->with('success', 'New password' . (($data['password'] ?? null) ? ' saved.' : ": {$password} (shown only now)"));
    }

    /** E-mail with a link where the employee sets a new password (to all e-mails of the account). */
    public function accountResetLink(Request $request, string $uuid): RedirectResponse
    {
        $e = $this->employeeByUuid($uuid);
        abort_if($e->user_id === null, 404);
        $user = DB::table('users')->where('id', $e->user_id)->first();
        abort_if($user === null, 404);
        abort_if($user->is_super_admin && ! $request->user()->is_super_admin, 403);
        $r = \App\Core\Security\AccountEmails::sendResetLink($user);
        if ($r['error'] !== null) {
            return back()->with('error', $r['error'] . ($r['to'] === [] ? ' Tick "…gets the password reset link" at an e-mail of the employee (Profile & job → Contact) or add a backup e-mail.' : ''));
        }

        return back()->with('success', 'Reset link sent to: ' . implode(', ', $r['to']) . '.');
    }

    /** Backup e-mail of the employee's account (reset link and login codes, not for login). */
    public function accountBackupEmail(Request $request, string $uuid): RedirectResponse
    {
        $e = $this->employeeByUuid($uuid);
        abort_if($e->user_id === null, 404);
        abort_unless($this->mayResetPassword($request, (int) $e->user_id), 403, 'This account has more rights than an employee account – change it in Administration → Users.');
        $d = $request->validate(['backup_email' => ['nullable', 'email', 'max:255']]);
        $mail = ! empty($d['backup_email']) ? mb_strtolower(trim($d['backup_email'])) : null;
        if ($mail !== null && mb_strtolower((string) DB::table('users')->where('id', $e->user_id)->value('email')) === $mail) {
            throw ValidationException::withMessages(['backup_email' => 'This is already the login e-mail.']);
        }
        DB::table('users')->where('id', $e->user_id)->update(['backup_email' => $mail, 'updated_at' => now()]);

        return back()->with('success', 'Backup e-mail saved.');
    }

    public function accountUnlink(string $uuid): RedirectResponse
    {
        $e = $this->employeeByUuid($uuid);
        DB::table('hr_employees')->where('id', $e->id)->update(['user_id' => null]);

        return back()->with('success', 'Account unlinked (the user account itself stays, see Administration → Users).');
    }

    public function payslipAccess(Request $request, string $uuid): RedirectResponse
    {
        $e = $this->employeeByUuid($uuid);
        abort_unless($request->user()->can('hr.payroll.manage') || $request->user()->can('core.role.manage'), 403);
        abort_if($e->user_id === null, 422, 'The employee has no ERP account.');
        $on = (bool) $request->validate(['on' => ['required', 'boolean']])['on'];
        $perm = DB::table('permissions')->where('code', 'hr.self.payslip')->value('id');
        abort_if($perm === null, 500, 'Run php artisan erp:sync.');
        if ($on) {
            DB::table('user_permission_overrides')->upsert([['user_id' => $e->user_id, 'permission_id' => $perm, 'effect' => 'grant']], ['user_id', 'permission_id'], ['effect']);
        } else {
            DB::table('user_permission_overrides')->upsert([['user_id' => $e->user_id, 'permission_id' => $perm, 'effect' => 'deny']], ['user_id', 'permission_id'], ['effect']);
        }
        $this->permissions->flush();

        return back()->with('success', $on ? 'The employee can see own payslips in My HR.' : 'Payslips hidden for the employee.');
    }

    // ------------------------------------------------------------------ ID cards

    public function idCards(Request $request): \Illuminate\Http\Response
    {
        $uuids = array_filter((array) $request->query('ids', []), 'is_string');
        $rows = DB::table('hr_employees as e')->leftJoin('hr_positions as p', 'p.id', '=', 'e.position_id')->leftJoin('hr_departments as d', 'd.id', '=', 'e.department_id')
            ->leftJoin('files as f', 'f.id', '=', 'e.photo_file_id')
            ->when($uuids !== [], fn ($q) => $q->whereIn('e.uuid', $uuids), fn ($q) => $q->where('e.status', 'active'))
            ->orderBy('e.name')->get(['e.*', 'p.name as position', 'd.name as department', 'f.path as photo_path', 'f.disk as photo_disk', 'f.mime_type as photo_mime']);

        return response((new \Modules\Hr\Services\IdCardHtml())->render($rows->all()), 200, ['Content-Type' => 'text/html; charset=UTF-8', 'X-Frame-Options' => 'SAMEORIGIN']);
    }

    // ------------------------------------------------------------------ helpers

    private function uniqueUsername(?string $username, ?int $exceptId): void
    {
        if ($username !== null && trim($username) !== '' && DB::table('hr_employees')->whereRaw('upper(username) = upper(?)', [trim($username)])
            ->when($exceptId, fn ($q) => $q->where('id', '<>', $exceptId))->exists()) {
            throw ValidationException::withMessages(['username' => 'This username is already used.']);
        }
    }

    private function uniqueCode(?string $code, ?int $exceptId): void
    {
        if ($code !== null && trim($code) !== '' && DB::table('hr_employees')->whereRaw('upper(code) = upper(?)', [trim($code)])
            ->when($exceptId, fn ($q) => $q->where('id', '<>', $exceptId))->exists()) {
            throw ValidationException::withMessages(['code' => 'This employee code is already used.']);
        }
    }

    /** @param array<string, mixed> $values @return array<string, mixed> */
    private function custom(array $values): array
    {
        $out = [];
        foreach ((array) HrSettings::get('employee.custom_fields') as $f) {
            $k = (string) ($f['key'] ?? '');
            if ($k !== '' && array_key_exists($k, $values)) {
                $v = $values[$k];
                $out[$k] = is_scalar($v) ? mb_substr(trim((string) $v), 0, 500) : null;
            }
        }

        return $out;
    }

    private function attachEmployeeRole(int $userId): void
    {
        $role = DB::table('roles')->where('code', 'employee')->value('id');
        if ($role) {
            DB::table('user_role')->insertOrIgnore(['user_id' => $userId, 'role_id' => $role]);
        }
    }

    /** Only accounts that are plain employee accounts may get a password from HR. */
    private function mayResetPassword(Request $request, int $userId): bool
    {
        if ($request->user()->can('core.user.edit')) {
            return ! (bool) DB::table('users')->where('id', $userId)->value('is_super_admin') || (bool) $request->user()->is_super_admin;
        }

        return $request->user()->can('hr.employee.manage') && $this->onlyEmployeeAccount($userId);
    }

    private function onlyEmployeeAccount(int $userId): bool
    {
        $u = DB::table('users')->where('id', $userId)->first(['is_super_admin']);
        if ($u === null || $u->is_super_admin) {
            return false;
        }
        $roles = DB::table('user_role as ur')->join('roles as r', 'r.id', '=', 'ur.role_id')->where('ur.user_id', $userId)->pluck('r.code')->all();
        $grants = DB::table('user_permission_overrides as o')->join('permissions as p', 'p.id', '=', 'o.permission_id')
            ->where('o.user_id', $userId)->where('o.effect', 'grant')->where('p.code', 'not like', 'hr.self.%')->exists();

        return array_diff($roles, ['employee']) === [] && ! $grants;
    }

    private function password(): string
    {
        return \App\Core\Security\PasswordPolicy::generate();
    }
}
