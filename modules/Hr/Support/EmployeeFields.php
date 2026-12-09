<?php

declare(strict_types=1);

namespace Modules\Hr\Support;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Throwable;

/** Employee fields: labels, validation, conversion to columns (form and import use the same rules). */
final class EmployeeFields
{
    /** field => [label, type, column]. type: text | date | bool | gender | status | list:<table> | manager | secret */
    public const FIELDS = [
        'code' => ['Employee code', 'text', 'code'],
        'username' => ['Username (login, instead of the e-mail)', 'text', 'username'],
        'first_name' => ['First name', 'text', 'first_name'],
        'middle_name' => ['Middle name', 'text', 'middle_name'],
        'last_name' => ['Last name', 'text', 'last_name'],
        'status' => ['Status (active / inactive)', 'status', 'status'],
        'department' => ['Department', 'list:hr_departments', 'department_id'],
        'position' => ['Position', 'list:hr_positions', 'position_id'],
        'group' => ['Group', 'list:hr_groups', 'group_id'],
        'experience_level' => ['Experience level', 'list:hr_experience_levels', 'experience_level_id'],
        'employment_type' => ['Employment type', 'list:hr_employment_types', 'employment_type_id'],
        'work_location' => ['Work location', 'list:hr_work_locations', 'work_location_id'],
        'manager' => ['Reports to (employee code or name)', 'manager', 'manager_id'],
        'join_date' => ['Date of joining', 'date', 'join_date'],
        'confirmation_date' => ['Confirmation date', 'date', 'confirmation_date'],
        'exit_date' => ['Date of leaving', 'date', 'exit_date'],
        'exit_reason' => ['Reason of leaving', 'text', 'exit_reason'],
        'birth_date' => ['Date of birth', 'date', 'birth_date'],
        'gender' => ['Gender', 'gender', 'gender'],
        'marital_status' => ['Marital status', 'text', 'marital_status'],
        'blood_group' => ['Blood group', 'text', 'blood_group'],
        'father_name' => ["Father's / spouse's name", 'text', 'father_name'],
        'nationality' => ['Nationality', 'text', 'nationality'],
        'passport_no' => ['Passport number', 'text', 'passport_no'],
        'phone' => ['Mobile', 'text', 'phone'],
        'alt_phone' => ['Other phone', 'text', 'alt_phone'],
        'email' => ['Work e-mail', 'email', 'email'],
        'personal_email' => ['Personal e-mail', 'email', 'personal_email'],
        'reset_work_email' => ['Work e-mail gets the password reset link', 'bool', 'reset_work_email'],
        'reset_personal_email' => ['Personal e-mail gets the password reset link', 'bool', 'reset_personal_email'],
        'address_current' => ['Current address', 'text', 'address_current'],
        'address_permanent' => ['Permanent address', 'text', 'address_permanent'],
        'emergency_name' => ['Emergency contact', 'text', 'emergency_name'],
        'emergency_relation' => ['Emergency contact – relation', 'text', 'emergency_relation'],
        'emergency_phone' => ['Emergency contact – phone', 'text', 'emergency_phone'],
        'pan' => ['PAN', 'secret', 'pan_enc'],
        'aadhaar' => ['Aadhaar', 'secret', 'aadhaar_enc'],
        'bank_account' => ['Bank account number', 'secret', 'bank_account_enc'],
        'bank_name' => ['Bank name', 'text', 'bank_name'],
        'bank_account_type' => ['Bank account type', 'text', 'bank_account_type'],
        'bank_ifsc' => ['IFSC', 'text', 'bank_ifsc'],
        'bank_branch' => ['Bank branch', 'text', 'bank_branch'],
        'uan' => ['UAN', 'text', 'uan'],
        'pf_number' => ['PF number', 'text', 'pf_number'],
        'esi_number' => ['ESI number', 'text', 'esi_number'],
        'pf_enabled' => ['PF applies (yes / no)', 'bool', 'pf_enabled'],
        'esi_enabled' => ['ESI applies (yes / no)', 'bool', 'esi_enabled'],
        'pt_enabled' => ['Professional Tax applies (yes / no)', 'bool', 'pt_enabled'],
        'attendance_required' => ['Attendance required (yes / no)', 'bool', 'attendance_required'],
        'nfc_uid' => ['NFC card ID', 'text', 'nfc_uid'],
        'notes' => ['Notes', 'text', 'notes'],
    ];

    /** Validation rules for the employee form (lists by id). @return array<string, mixed> */
    public static function rules(?int $employeeId): array
    {
        $r = [];
        foreach (self::FIELDS as $f => [, $type]) {
            $r[$f] = match (true) {
                $f === 'first_name' => ['required', 'string', 'max:100'],
                $f === 'code' => ['nullable', 'string', 'max:30', 'regex:/^[A-Za-z0-9._\/-]+$/'],
                $f === 'username' => ['nullable', 'string', 'max:60', 'regex:/^[A-Za-z0-9._-]+$/'],
                $type === 'date' => ['nullable', 'date'],
                $type === 'bool' => ['boolean'],
                $type === 'status' => ['required', Rule::in(['active', 'inactive'])],
                $type === 'gender' => ['nullable', Rule::in(['male', 'female', 'other'])],
                $type === 'email' => ['nullable', 'email', 'max:190'],
                str_starts_with($type, 'list:') => ['nullable', 'integer', 'exists:' . substr($type, 5) . ',id'],
                $type === 'manager' => ['nullable', 'integer', 'exists:hr_employees,id', $employeeId ? 'not_in:' . $employeeId : 'nullable'],
                $type === 'secret' => ['nullable', 'string', 'max:40'],
                in_array($f, ['address_current', 'address_permanent', 'notes'], true) => ['nullable', 'string', 'max:2000'],
                default => ['nullable', 'string', 'max:190'],
            };
        }
        $r['pan'][] = 'regex:/^[A-Za-z]{5}[0-9]{4}[A-Za-z]$/';
        $r['aadhaar'][] = 'regex:/^[0-9 ]{12,14}$/';
        $r['approvers'] = ['array'];
        $r['approvers.*'] = ['integer', 'exists:hr_employees,id'];
        $r['custom'] = ['array'];
        $r['clear_secrets'] = ['array'];
        $r['clear_secrets.*'] = [Rule::in(['pan', 'aadhaar', 'bank_account'])];

        return $r;
    }

    /**
     * Columns from validated form data. Secret fields: '' clears, null (not sent / masked) keeps.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public static function columns(array $data, bool $isNew): array
    {
        $out = [];
        foreach (self::FIELDS as $f => [, $type, $col]) {
            if (! array_key_exists($f, $data)) {
                continue;
            }
            $v = $data[$f];
            if ($type === 'secret') {
                if ($v === null && ! $isNew) {
                    continue;
                }
                $out[$col] = Sensitive::encrypt($v === null ? null : strtoupper((string) $v));
                continue;
            }
            if ($f === 'code' && ($v === null || $v === '')) {
                if ($isNew) {
                    $out['code'] = null;        // the database assigns the next number
                }
                continue;
            }
            $out[$col] = is_string($v) ? (trim($v) === '' ? null : trim($v)) : $v;
        }
        foreach ((array) ($data['clear_secrets'] ?? []) as $f) {
            if (isset(self::FIELDS[$f]) && self::FIELDS[$f][1] === 'secret') {
                $out[self::FIELDS[$f][2]] = null;
            }
        }
        if (isset($out['bank_ifsc'])) {
            $out['bank_ifsc'] = strtoupper((string) $out['bank_ifsc']);
        }

        return $out;
    }

    // ------------------------------------------------------------------ import

    /** Import: several columns may go into one of these (joined with ", "); "newcustom" = one new extra field per column. */
    public const MULTI = ['address_current', 'address_permanent', 'notes', 'newcustom'];

    /** Import: header text → field (also pay heads "Salary: BASIC"). */
    public static function guess(string $header, array $payHeads): ?string
    {
        $h = trim((string) preg_replace('/[^a-z0-9]+/', ' ', strtolower($header)));
        $aliases = [
            'code' => ['employee code', 'emp code', 'emp id', 'employee id', 'code', 'id', 'staff id', 'emp no', 'employee no'],
            'username' => ['username', 'user name', 'login', 'login id', 'user id', 'userid'],
            'middle_name' => ['middle name', 'middlename'],
            'nationality' => ['nationality'],
            'passport_no' => ['passport no', 'passport number', 'passport'],
            'bank_account_type' => ['bank acc type', 'account type', 'bank account type'],
            'address_permanent' => ['per add line1', 'per add line2', 'per add city', 'per add state', 'per add country', 'per add pincode', 'permanent address'],
            'address_current' => ['local add line1', 'local add line2', 'local add city', 'local add state', 'local add country', 'local add pincode', 'current address', 'address', 'present address', 'correspondence address'],
            'same_address' => ['same add', 'same address'],
            'first_name' => ['first name', 'name', 'employee name', 'full name', 'given name'],
            'last_name' => ['last name', 'surname', 'family name'],
            'status' => ['status', 'active'],
            'department' => ['department', 'dept'],
            'position' => ['position', 'designation', 'job title', 'title', 'role'],
            'group' => ['group', 'team'],
            'experience_level' => ['experience level', 'level', 'grade', 'experience'],
            'employment_type' => ['employment type', 'type', 'employee type'],
            'work_location' => ['work location', 'location', 'branch', 'site', 'loc code', 'location code'],
            'manager' => ['reports to', 'reporting manager', 'manager', 'reporting to', 'supervisor'],
            'join_date' => ['date of joining', 'joining date', 'doj', 'join date', 'joined'],
            'confirmation_date' => ['confirmation date', 'date of confirmation'],
            'exit_date' => ['date of leaving', 'exit date', 'dol', 'leaving date', 'relieving date', 'last working day'],
            'exit_reason' => ['reason of leaving', 'exit reason', 'reason'],
            'birth_date' => ['date of birth', 'dob', 'birth date', 'birthday'],
            'gender' => ['gender', 'sex'],
            'marital_status' => ['marital status'],
            'blood_group' => ['blood group', 'blood'],
            'father_name' => ['father name', 'fathers name', 'father s name', 'spouse name', 'father spouse name'],
            'phone' => ['mobile', 'phone', 'mobile no', 'mobile number', 'contact no', 'contact number', 'phone number'],
            'alt_phone' => ['alternate phone', 'other phone', 'alternate mobile', 'alt phone'],
            'email' => ['work email', 'official email', 'email', 'e mail', 'email id', 'company email'],
            'personal_email' => ['personal email', 'personal e mail', 'private email'],
            'emergency_name' => ['emergency contact', 'emergency contact name', 'emergency name'],
            'emergency_relation' => ['emergency relation', 'relation', 'emergency contact relation'],
            'emergency_phone' => ['emergency phone', 'emergency contact number', 'emergency number', 'emergency mobile'],
            'pan' => ['pan', 'pan no', 'pan number', 'pan card'],

            'aadhaar' => ['aadhaar', 'aadhar', 'aadhaar no', 'aadhar no', 'aadhaar number', 'aadhar number', 'uid', 'identification no'],
            'bank_account' => ['bank account', 'account no', 'account number', 'bank account no', 'bank account number', 'a c no', 'bank acc no'],
            'bank_name' => ['bank name', 'bank'],
            'bank_ifsc' => ['ifsc', 'ifsc code', 'bank ifsc'],
            'bank_branch' => ['branch name', 'bank branch'],
            'uan' => ['uan', 'uan no', 'uan number'],
            'newcustom' => ['leave policy', 'payroll policy'],
            'pf_number' => ['pf no', 'pf number', 'pf account', 'epf no'],
            'esi_number' => ['esi no', 'esi number', 'esic no', 'ip number'],
            'pf_enabled' => ['pf applicable', 'pf'],
            'esi_enabled' => ['esi applicable', 'esi', 'esic'],
            'pt_enabled' => ['pt applicable', 'professional tax'],
            'nfc_uid' => ['nfc', 'card id', 'nfc card'],
            'notes' => ['notes', 'remarks', 'comment', 'comments'],
        ];
        $norm = fn (string $x) => trim((string) preg_replace('/[^a-z0-9]+/', ' ', strtolower($x)));
        foreach (self::FIELDS as $field => [$label]) {        // the labels of our own template
            if ($norm($label) === $h) {
                return $field;
            }
        }
        foreach ($aliases as $field => $names) {
            if (in_array($h, $names, true)) {
                return $field;
            }
        }
        foreach ($payHeads as $code => $name) {
            $c = strtolower((string) $code);
            $n = trim((string) preg_replace('/[^a-z0-9]+/', ' ', strtolower((string) $name)));
            if (in_array($h, [$c, $n, "salary {$c}", "salary {$n}", "salary {$n} monthly", str_replace('_', ' ', $c)], true)) {
                return "salary:{$code}";
            }
        }
        if (in_array($h, ['ctc', 'gross', 'gross salary', 'monthly salary', 'salary', 'monthly gross'], true)) {
            return null;     // shown to the user to map by hand (to Basic, etc.)
        }

        return null;
    }

    /** Import value → column value. @return array{0: mixed, 1: ?string} value, error */
    public static function parse(string $field, string $raw, bool $createLists): array
    {
        $v = trim($raw);
        $type = self::FIELDS[$field][1] ?? 'text';
        if ($v === '') {
            return [null, null];
        }
        try {
            return match (true) {
                $type === 'date' => [self::date($v), null],
                $type === 'bool' => [in_array(strtolower($v), ['1', 'yes', 'y', 'true', 'x', 'applicable', 'on'], true), null],
                $type === 'status' => [in_array(strtolower($v), ['inactive', 'left', 'resigned', 'terminated', 'no', '0', 'exit', 'relieved'], true) ? 'inactive' : 'active', null],
                $type === 'gender' => [match (strtolower(substr($v, 0, 1))) { 'm' => 'male', 'f' => 'female', default => 'other' }, null],
                str_starts_with($type, 'list:') => [self::listId(substr($type, 5), $v, $createLists), null],
                $type === 'secret' => [preg_replace('/\s+/', '', strtoupper($v)), null],
                in_array($field, ['phone', 'alt_phone', 'emergency_phone'], true) => [strlen((string) preg_replace('/\D/', '', $v)) < 6 ? null : $v, null],   // "91" = only the country code
                $type === 'email' => [filter_var($v, FILTER_VALIDATE_EMAIL) ? strtolower($v) : null, filter_var($v, FILTER_VALIDATE_EMAIL) ? null : "not an e-mail: {$v}"],
                default => [$v, null],
            };
        } catch (Throwable $e) {
            return [null, $e->getMessage()];
        }
    }

    public static function date(string $v): string
    {
        $v = trim($v);
        if (preg_match('/^\d{4}-\d{2}-\d{2}/', $v)) {
            return substr($v, 0, 10);
        }
        if (preg_match('#^(\d{1,2})[./-](\d{1,2})[./-](\d{2,4})$#', $v, $m)) {      // Indian order: day / month / year
            $y = (int) $m[3] < 100 ? 2000 + (int) $m[3] - ((int) $m[3] > 50 ? 100 : 0) : (int) $m[3];
            if (! checkdate((int) $m[2], (int) $m[1], $y)) {
                throw new \RuntimeException("not a date: {$v}");
            }

            return sprintf('%04d-%02d-%02d', $y, (int) $m[2], (int) $m[1]);
        }
        if (is_numeric($v) && (float) $v > 20000 && (float) $v < 80000) {          // Excel serial number
            return gmdate('Y-m-d', (int) round(((float) $v - 25569) * 86400));
        }

        return CarbonImmutable::parse($v)->toDateString();
    }

    public static function listId(string $table, string $name, bool $create): ?int
    {
        $id = DB::table($table)->whereRaw('lower(name) = lower(?)', [trim($name)])->value('id');
        if ($id === null && $create) {
            $id = DB::table($table)->insertGetId(['name' => trim($name)]);
        }

        return $id !== null ? (int) $id : null;
    }
}
