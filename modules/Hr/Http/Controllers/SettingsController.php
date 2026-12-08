<?php

declare(strict_types=1);

namespace Modules\Hr\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Hr\Support\HrSettings;

/** HR → Settings: every list (departments, positions, shifts, leave types, pay heads …) and the general settings. */
final class SettingsController extends HrController
{
    /**
     * list => table, fields (name => type), where it is used (table.column).
     * Types: text, long, bool, int, num, time, color, enum:a|b, codes (text[]), weekly (jsonb), ref:table
     */
    public const LISTS = [
        'departments' => ['hr_departments', ['name' => 'text', 'is_active' => 'bool'], ['hr_employees.department_id', 'hr_positions.department_id', 'hr_policies.department_id']],
        'positions' => ['hr_positions', ['name' => 'text', 'department_id' => 'ref:hr_departments', 'description' => 'long', 'is_active' => 'bool'], ['hr_employees.position_id', 'hr_policies.position_id']],
        'groups' => ['hr_groups', ['name' => 'text', 'description' => 'long', 'is_active' => 'bool'], ['hr_employees.group_id', 'hr_shift_assignments.group_id', 'hr_policies.group_id']],
        'experience_levels' => ['hr_experience_levels', ['name' => 'text', 'is_active' => 'bool'], ['hr_employees.experience_level_id']],
        'employment_types' => ['hr_employment_types', ['name' => 'text', 'is_active' => 'bool'], ['hr_employees.employment_type_id']],
        'document_types' => ['hr_document_types', ['name' => 'text', 'is_active' => 'bool'], ['hr_employee_files.document_type_id']],
        'work_locations' => ['hr_work_locations', ['name' => 'text', 'latitude' => 'num', 'longitude' => 'num', 'radius_m' => 'int', 'is_active' => 'bool'], ['hr_employees.work_location_id', 'hr_attendance_punches.location_id']],
        'shifts' => ['hr_shifts', ['name' => 'text', 'start_time' => 'time', 'end_time' => 'time', 'break_minutes' => 'int', 'early_in_minutes' => 'int', 'grace_minutes' => 'int',
            'half_day_after_min' => 'int', 'absent_after_min' => 'int', 'min_hours_full' => 'num', 'weekly_off' => 'weekly', 'color' => 'color', 'is_default' => 'bool', 'is_active' => 'bool'],
            ['hr_shift_assignments.shift_id', 'hr_attendance.shift_id']],
        'leave_types' => ['hr_leave_types', ['code' => 'text', 'name' => 'text', 'color' => 'color', 'is_paid' => 'bool', 'annual_quota' => 'num', 'accrual' => 'enum:yearly|monthly|none',
            'carry_forward' => 'bool', 'carry_forward_max' => 'num', 'encashable' => 'bool', 'encash_max' => 'num', 'encash_basis' => 'enum:basic|gross', 'sandwich' => 'bool',
            'half_day' => 'bool', 'allow_negative' => 'bool', 'max_days' => 'num', 'min_notice_days' => 'int', 'document_after_days' => 'num', 'gender' => 'enum:|male|female', 'is_active' => 'bool'],
            ['hr_leave_requests.leave_type_id', 'hr_leave_ledger.leave_type_id']],
        'pay_heads' => ['hr_pay_heads', ['code' => 'text', 'name' => 'text', 'kind' => 'enum:earning|deduction|employer',
            'calc' => 'enum:fixed|percent|manual|pf_employee|pf_employer|esi_employee|esi_employer|pt|reimbursement|encashment', 'percent' => 'num', 'percent_of' => 'codes',
            'prorate' => 'bool', 'pf_base' => 'bool', 'esi_base' => 'bool', 'taxable' => 'bool', 'on_payslip' => 'bool', 'is_active' => 'bool'],
            ['hr_salary_lines.pay_head_id', 'hr_payslip_lines.pay_head_id']],
        'expense_categories' => ['hr_expense_categories', ['name' => 'text', 'description' => 'long', 'max_per_claim' => 'num', 'monthly_limit' => 'num', 'requires_receipt' => 'bool', 'is_active' => 'bool'],
            ['hr_expense_claims.category_id']],
    ];

    public function index(): Response
    {
        $lists = [];
        foreach (self::LISTS as $key => [$table, $fields]) {
            $rows = DB::table($table)->orderBy('sort')->orderBy('id')->get(array_merge(['id', 'version'], array_keys($fields)));
            foreach ($rows as $r) {
                if (isset($r->weekly_off)) {
                    $r->weekly_off = json_decode((string) $r->weekly_off, true) ?: [];
                }
                if (isset($fields['percent_of'])) {
                    $r->percent_of = trim((string) $r->percent_of, '{}') === '' ? [] : explode(',', trim((string) $r->percent_of, '{}'));
                }
                foreach (['start_time', 'end_time'] as $t) {
                    if (isset($r->{$t})) {
                        $r->{$t} = substr((string) $r->{$t}, 0, 5);
                    }
                }
            }
            $lists[$key] = $rows;
        }

        return Inertia::render('hr/Settings', [
            'lists' => $lists,
            'settings' => HrSettings::all(),
            'timezones' => ['Asia/Kolkata', 'Asia/Dubai', 'Asia/Singapore', 'Europe/London', 'Europe/Warsaw', 'UTC'],
        ]);
    }

    public function saveList(Request $request, string $list): RedirectResponse
    {
        abort_unless(isset(self::LISTS[$list]), 404);
        [$table, $fields, $usedIn] = self::LISTS[$list];
        $rules = ['rows' => ['present', 'array', 'max:500'], 'rows.*.id' => ['nullable', 'integer']];
        foreach ($fields as $f => $type) {
            $rules["rows.*.{$f}"] = match (true) {
                $f === 'name' || ($f === 'code' && $list !== 'pay_heads') => ['required', 'string', 'max:120'],
                $f === 'code' => ['required', 'string', 'regex:/^[A-Z0-9_]{1,20}$/'],
                $type === 'text' => ['nullable', 'string', 'max:190'],
                $type === 'long' => ['nullable', 'string', 'max:5000'],
                $type === 'bool' => ['boolean'],
                $type === 'int' => ['nullable', 'integer', 'min:0', 'max:100000'],
                $type === 'num' => ['nullable', 'numeric', 'min:-1000000000', 'max:1000000000'],
                $type === 'time' => ['required', 'date_format:H:i'],
                $type === 'color' => ['nullable', 'regex:/^#[0-9a-fA-F]{6}$/'],
                str_starts_with($type, 'enum:') => ['nullable', Rule::in(explode('|', substr($type, 5)))],
                $type === 'codes' => ['array'],
                $type === 'weekly' => ['array'],
                str_starts_with($type, 'ref:') => ['nullable', 'integer', 'exists:' . substr($type, 4) . ',id'],
                default => ['nullable'],
            };
        }
        if ($list === 'leave_types') {
            $rules['rows.*.code'] = ['required', 'string', 'regex:/^[A-Za-z0-9_-]{1,12}$/'];
        }
        $rows = $request->validate($rules)['rows'];

        $names = array_map(fn ($r) => mb_strtolower(trim((string) ($r['code'] ?? $r['name']))), $rows);
        if (count($names) !== count(array_unique($names))) {
            throw ValidationException::withMessages(['rows' => 'Two rows have the same ' . (isset($fields['code']) ? 'code' : 'name') . '.']);
        }
        if ($list === 'shifts' && count(array_filter($rows, fn ($r) => ! empty($r['is_default']))) > 1) {
            throw ValidationException::withMessages(['rows' => 'Only one shift can be the default.']);
        }

        $result = $this->guardWrite(function () use ($table, $fields, $usedIn, $rows): array {
            $keep = [];
            $deactivated = 0;
            if (isset($fields['is_default'])) {
                DB::table($table)->update(['is_default' => false]);
            }
            foreach ($rows as $i => $r) {
                $data = ['sort' => ($i + 1) * 10];
                foreach ($fields as $f => $type) {
                    $v = $r[$f] ?? null;
                    $data[$f] = match (true) {
                        $type === 'bool' => (bool) $v,
                        $type === 'codes' => '{' . implode(',', array_map(fn ($c) => preg_replace('/[^A-Z0-9_]/', '', strtoupper((string) $c)), (array) $v)) . '}',
                        $type === 'weekly' => json_encode(array_values(array_filter(array_map(fn ($w) => [
                            'day' => (int) ($w['day'] ?? 0),
                            ...(! empty($w['weeks']) ? ['weeks' => array_values(array_map('intval', (array) $w['weeks']))] : []),
                        ], (array) $v), fn ($w) => $w['day'] >= 1 && $w['day'] <= 7))),
                        $type === 'enum:|male|female' => $v ?: null,
                        is_string($v) => trim($v) === '' ? null : trim($v),
                        default => $v,
                    };
                }
                foreach (['radius_m' => 150, 'break_minutes' => 0, 'early_in_minutes' => 120, 'grace_minutes' => 0, 'half_day_after_min' => 120, 'absent_after_min' => 240,
                    'annual_quota' => 0, 'color' => '#57ace9', 'accrual' => 'none', 'encash_basis' => 'basic'] as $f => $def) {
                    if (array_key_exists($f, $data) && $data[$f] === null) {
                        $data[$f] = $def;
                    }
                }
                if (! empty($r['id']) && DB::table($table)->where('id', $r['id'])->exists()) {
                    DB::table($table)->where('id', $r['id'])->update($data);
                    $keep[] = (int) $r['id'];
                } else {
                    $keep[] = (int) DB::table($table)->insertGetId($data);
                }
            }
            foreach (DB::table($table)->whereNotIn('id', $keep ?: [0])->pluck('id') as $id) {
                $used = false;
                foreach ($usedIn as $ref) {
                    [$t, $c] = explode('.', $ref);
                    if (DB::table($t)->where($c, $id)->exists()) {
                        $used = true;
                        break;
                    }
                }
                if ($used) {
                    DB::table($table)->where('id', $id)->update(['is_active' => false]);
                    $deactivated++;
                } else {
                    DB::table($table)->where('id', $id)->delete();
                }
            }

            return ['deactivated' => $deactivated];
        });

        return back()->with('success', 'Saved.' . ($result['deactivated'] ? " {$result['deactivated']} removed row(s) are in use and were only deactivated." : ''));
    }

    public function saveGeneral(Request $request): RedirectResponse
    {
        $d = $request->validate([
            'timezone' => ['required', 'timezone'],
            'employee_code_prefix' => ['required', 'string', 'max:10', 'regex:/^[A-Za-z0-9_-]+$/'],
            'custom_fields' => ['array', 'max:30'],
            'custom_fields.*.key' => ['required', 'string', 'regex:/^[a-z][a-z0-9_]{0,30}$/'],
            'custom_fields.*.label' => ['required', 'string', 'max:60'],
            'custom_fields.*.type' => ['required', Rule::in(['text', 'number', 'date', 'select'])],
            'custom_fields.*.options' => ['nullable', 'string', 'max:500'],
            'pf' => ['array'], 'pf.rate_employee' => ['numeric', 'min:0', 'max:100'], 'pf.rate_employer' => ['numeric', 'min:0', 'max:100'],
            'pf.wage_ceiling' => ['numeric', 'min:0'], 'pf.apply_ceiling' => ['boolean'],
            'esi' => ['array'], 'esi.rate_employee' => ['numeric', 'min:0', 'max:100'], 'esi.rate_employer' => ['numeric', 'min:0', 'max:100'], 'esi.gross_limit' => ['numeric', 'min:0'],
            'pt' => ['array'], 'pt.state' => ['nullable', 'string', 'max:60'], 'pt.slabs' => ['array', 'max:30'],
            'pt.slabs.*.from' => ['required', 'numeric', 'min:0'], 'pt.slabs.*.to' => ['nullable', 'numeric', 'min:0'],
            'pt.slabs.*.amount' => ['required', 'numeric', 'min:0'], 'pt.slabs.*.february' => ['nullable', 'numeric', 'min:0'],
            'rounding' => ['required', Rule::in(['rupee', 'paise'])],
            'absent_is_lop' => ['boolean'],
            'email_subject' => ['required', 'string', 'max:200'],
            'email_body' => ['required', 'string', 'max:3000'],
            'payslip_footer' => ['nullable', 'string', 'max:500'],
            'attendance_web' => ['boolean'],
            'attendance_web_location' => ['required', Rule::in(['off', 'record', 'required'])],
            'attendance_mobile' => ['boolean'],
            'attendance_nfc' => ['boolean'],
            'expense_self_approval' => ['boolean'],
            'idcard' => ['array'], 'idcard.color' => ['required', 'regex:/^#[0-9a-fA-F]{6}$/'], 'idcard.valid_years' => ['integer', 'min:0', 'max:10'],
            'idcard.show_blood_group' => ['boolean'], 'idcard.show_emergency' => ['boolean'], 'idcard.show_phone' => ['boolean'], 'idcard.back_text' => ['nullable', 'string', 'max:400'],
        ]);
        $uid = $this->userId($request);
        $slabs = array_values(array_map(fn ($s) => ['from' => (float) $s['from'], 'to' => isset($s['to']) && $s['to'] !== '' ? (float) $s['to'] : null,
            'amount' => (float) $s['amount'], 'february' => isset($s['february']) && $s['february'] !== '' ? (float) $s['february'] : null], $d['pt']['slabs'] ?? []));
        usort($slabs, fn ($a, $b) => $a['from'] <=> $b['from']);

        $put = [
            'timezone' => $d['timezone'],
            'employee.code_prefix' => strtoupper($d['employee_code_prefix']),
            'employee.custom_fields' => array_values(array_map(fn ($f) => ['key' => $f['key'], 'label' => $f['label'], 'type' => $f['type'],
                'options' => $f['type'] === 'select' ? array_values(array_filter(array_map('trim', explode(',', (string) ($f['options'] ?? ''))))) : []], $d['custom_fields'] ?? [])),
            'payroll.pf' => array_map(fn ($v) => is_bool($v) ? $v : (float) $v, $d['pf'] ?? []),
            'payroll.esi' => array_map('floatval', $d['esi'] ?? []),
            'payroll.pt' => ['state' => (string) ($d['pt']['state'] ?? ''), 'slabs' => $slabs],
            'payroll.rounding' => $d['rounding'],
            'payroll.absent_is_lop' => (bool) ($d['absent_is_lop'] ?? false),
            'payslip.email_subject' => $d['email_subject'],
            'payslip.email_body' => $d['email_body'],
            'payslip.footer' => (string) ($d['payslip_footer'] ?? ''),
            'attendance.web' => (bool) ($d['attendance_web'] ?? false),
            'attendance.web_location' => $d['attendance_web_location'],
            'attendance.mobile' => (bool) ($d['attendance_mobile'] ?? false),
            'attendance.nfc' => (bool) ($d['attendance_nfc'] ?? false),
            'expense.self_approval' => (bool) ($d['expense_self_approval'] ?? false),
            'idcard' => $d['idcard'] ?? [],
        ];
        $this->guardWrite(function () use ($put, $uid): void {
            foreach ($put as $k => $v) {
                HrSettings::put($k, $v, $uid);
            }
        });

        return back()->with('success', 'Settings saved.');
    }
}
