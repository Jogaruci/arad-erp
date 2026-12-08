<?php

declare(strict_types=1);

namespace Modules\Hr\Http\Controllers;

use App\Core\Support\SimpleXlsx;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Hr\Support\EmployeeFields;
use Modules\Hr\Support\HrSettings;
use Modules\Hr\Support\Sensitive;
use Modules\Hr\Support\TableReader;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Import of the employee list from Excel (.xlsx) or CSV: columns are matched to the fields by their header
 * (can be changed by hand), existing employees (same code) are updated, new ones added; optional salary columns.
 */
final class ImportController extends HrController
{
    private const DIR = 'hr/import-tmp';

    public function show(): Response
    {
        return Inertia::render('hr/Import', [
            'logins' => session()->get('hr.logins') ? route('hr.import.logins', session()->get('hr.logins')) : null,
            'fields' => $this->fieldList(),
            'multi' => EmployeeFields::MULTI,
        ]);
    }

    /** Step 1: read the file, guess the columns. */
    public function preview(Request $request): JsonResponse
    {
        $request->validate(['file' => ['required', 'file', 'max:10240']]);
        $file = $request->file('file');
        $ext = strtolower($file->getClientOriginalExtension());
        if (! in_array($ext, ['xlsx', 'csv', 'txt'], true)) {
            throw ValidationException::withMessages(['file' => 'Use an Excel file (.xlsx) or CSV. Save .xls files as .xlsx first.']);
        }
        $table = TableReader::read($file->getRealPath(), $ext);
        $token = (string) Str::uuid();
        Storage::disk('local')->put(self::DIR . "/{$token}.json", json_encode($table, JSON_UNESCAPED_UNICODE));
        $heads = DB::table('hr_pay_heads')->where('is_active', true)->whereIn('calc', ['fixed', 'percent'])->pluck('name', 'code')->all();
        $map = [];
        $used = [];
        foreach ($table['header'] as $i => $h) {
            $g = EmployeeFields::guess($h, $heads);
            if ($g !== null && (! isset($used[$g]) || in_array($g, EmployeeFields::MULTI, true))) {
                $map[$i] = $g;
                $used[$g] = true;
            } else {
                $map[$i] = null;
            }
        }
        // one "Name" column and no last name: split it
        $split = in_array('first_name', $map, true) && ! in_array('last_name', $map, true);

        return response()->json(['token' => $token, 'header' => $table['header'], 'rows' => array_slice($table['rows'], 0, 8), 'count' => count($table['rows']),
            'map' => $map, 'split' => $split, 'fileName' => $file->getClientOriginalName()]);
    }

    /** Step 2: import with the chosen column → field mapping. */
    public function store(Request $request): RedirectResponse
    {
        $d = $request->validate([
            'token' => ['required', 'uuid'],
            'map' => ['required', 'array'],
            'map.*' => ['nullable', 'string', 'max:40'],
            'split_name' => ['boolean'],
            'create_lists' => ['boolean'],
            'update_existing' => ['boolean'],
            'salary_from' => ['nullable', 'date'],
            'create_accounts' => ['boolean'],
        ]);
        $path = self::DIR . "/{$d['token']}.json";
        abort_unless(Storage::disk('local')->exists($path), 422, 'The uploaded file expired – upload it again.');
        $table = json_decode((string) Storage::disk('local')->get($path), true);
        $fields = array_keys($this->fieldList());
        $map = [];
        foreach ($d['map'] as $i => $f) {
            if ($f !== null && $f !== '' && (in_array($f, $fields, true) || $f === 'same_address')) {
                $map[(int) $i] = $f;
            }
        }
        if (! in_array('first_name', $map, true)) {
            throw ValidationException::withMessages(['map' => 'Choose the column with the (first) name.']);
        }
        $heads = DB::table('hr_pay_heads')->pluck('id', 'code')->all();

        // "+ new extra field": one extra employee field per such column (HR → Settings → General)
        $custom = (array) HrSettings::get('employee.custom_fields');
        $customKeys = array_column($custom, 'key');
        foreach ($map as $i => $f) {
            if ($f !== 'newcustom') {
                continue;
            }
            $label = trim((string) ($table['header'][$i] ?? '')) ?: 'Column ' . ($i + 1);
            $key = trim((string) preg_replace('/[^a-z0-9]+/', '_', strtolower($label)), '_') ?: 'field_' . ($i + 1);
            $key = preg_match('/^[a-z]/', $key) ? substr($key, 0, 30) : substr('f_' . $key, 0, 30);
            if (! in_array($key, $customKeys, true)) {
                $custom[] = ['key' => $key, 'label' => ucfirst(str_replace('_', ' ', $label)), 'type' => 'text', 'options' => []];
                $customKeys[] = $key;
            }
            $map[$i] = 'custom:' . $key;
        }
        HrSettings::put('employee.custom_fields', array_values($custom), $this->userId($request));

        $stats = ['added' => 0, 'updated' => 0, 'skipped' => 0, 'salaries' => 0];
        $errors = [];
        $managers = [];
        $imported = [];
        $this->guardWrite(function () use ($table, $map, $d, $heads, $request, &$stats, &$errors, &$managers, &$imported): void {
            foreach ($table['rows'] as $n => $row) {
                $line = $n + 2;
                $cols = [];
                $salary = [];
                $extra = [];
                $joined = [];
                $sameAddress = false;
                $managerRef = null;
                foreach ($map as $i => $field) {
                    $raw = (string) ($row[$i] ?? '');
                    if (str_starts_with($field, 'custom:')) {
                        if (trim($raw) !== '') {
                            $extra[substr($field, 7)] = mb_substr(trim($raw), 0, 500);
                        }
                        continue;
                    }
                    if ($field === 'same_address') {
                        $sameAddress = in_array(strtolower(trim($raw)), ['y', 'yes', '1', 'true'], true);
                        continue;
                    }
                    if (in_array($field, EmployeeFields::MULTI, true)) {
                        if (trim($raw) !== '') {
                            $joined[$field][] = trim($raw);
                        }
                        continue;
                    }
                    if (str_starts_with($field, 'salary:')) {
                        $v = str_replace([',', ' ', '₹'], '', $raw);
                        if ($v !== '' && is_numeric($v)) {
                            $salary[substr($field, 7)] = (float) $v;
                        }
                        continue;
                    }
                    if ($field === 'manager') {
                        $managerRef = trim($raw) ?: null;
                        continue;
                    }
                    [$v, $err] = EmployeeFields::parse($field, $raw, (bool) ($d['create_lists'] ?? true));
                    if ($err) {
                        $errors[] = "Row {$line}: " . EmployeeFields::FIELDS[$field][0] . " – {$err}";
                    }
                    $col = EmployeeFields::FIELDS[$field][2];
                    if ($v !== null) {
                        $cols[$col] = EmployeeFields::FIELDS[$field][1] === 'secret' ? Sensitive::encrypt((string) $v) : $v;
                    }
                }
                foreach ($joined as $field => $parts) {
                    $cols[EmployeeFields::FIELDS[$field][2]] = implode(', ', array_unique($parts));
                }
                if ($sameAddress && empty($cols['address_current']) && ! empty($cols['address_permanent'])) {
                    $cols['address_current'] = $cols['address_permanent'];
                }
                if ($extra) {
                    $cols['custom'] = json_encode($extra, JSON_UNESCAPED_UNICODE);
                }
                if (! empty($cols['username'])
                    && DB::table('hr_employees')->whereRaw('upper(username) = upper(?)', [$cols['username']])
                        ->when(! empty($cols['code']), fn ($q) => $q->whereRaw('upper(code) <> upper(?)', [$cols['code']]))->exists()) {
                    $errors[] = "Row {$line}: username {$cols['username']} is used by another employee – not set";
                    unset($cols['username']);
                }
                if (! empty($d['split_name']) && isset($cols['first_name']) && ! isset($cols['last_name']) && str_contains(trim($cols['first_name']), ' ')) {
                    $parts = preg_split('/\s+/', trim($cols['first_name'])) ?: [];
                    $cols['last_name'] = array_pop($parts);
                    $cols['first_name'] = implode(' ', $parts);
                }
                if (empty($cols['first_name'])) {
                    $stats['skipped']++;
                    continue;
                }
                if (! isset($cols['status'])) {
                    $cols['status'] = ! empty($cols['exit_date']) && $cols['exit_date'] <= now()->toDateString() ? 'inactive' : 'active';
                }
                $existing = ! empty($cols['code']) ? DB::table('hr_employees')->whereRaw('upper(code) = upper(?)', [$cols['code']])->first(['id']) : null;
                if ($existing && empty($d['update_existing'])) {
                    $stats['skipped']++;
                    continue;
                }
                if ($existing) {
                    if (isset($cols['custom'])) {
                        $old = (array) json_decode((string) DB::table('hr_employees')->where('id', $existing->id)->value('custom'), true);
                        $cols['custom'] = json_encode(array_merge($old, $extra), JSON_UNESCAPED_UNICODE);
                    }
                    DB::table('hr_employees')->where('id', $existing->id)->update($cols);
                    $id = (int) $existing->id;
                    $stats['updated']++;
                } else {
                    $id = (int) DB::table('hr_employees')->insertGetId($cols + ['created_by' => $this->userId($request)]);
                    $stats['added']++;
                }
                $imported[] = $id;
                if ($managerRef) {
                    $managers[$id] = $managerRef;
                }
                if ($salary) {
                    $from = $d['salary_from'] ?? ($cols['join_date'] ?? null) ?? CarbonImmutable::now(HrSettings::tz())->startOfMonth()->toDateString();
                    $sid = DB::table('hr_salaries')->where('employee_id', $id)->where('effective_from', $from)->value('id')
                        ?? DB::table('hr_salaries')->insertGetId(['employee_id' => $id, 'effective_from' => $from, 'note' => 'Imported', 'created_by' => $this->userId($request)]);
                    foreach ($salary as $code => $amount) {
                        if (isset($heads[$code])) {
                            DB::table('hr_salary_lines')->where('salary_id', $sid)->where('pay_head_id', $heads[$code])->delete();
                            DB::table('hr_salary_lines')->insert(['salary_id' => $sid, 'pay_head_id' => $heads[$code], 'amount' => $amount]);
                        }
                    }
                    $stats['salaries']++;
                }
            }
            // "reports to" after all rows exist (code or name)
            foreach ($managers as $id => $ref) {
                $m = DB::table('hr_employees')->where(fn ($q) => $q->whereRaw('upper(code) = upper(?)', [$ref])->orWhereRaw('lower(name) = lower(?)', [$ref]))->where('id', '<>', $id)->value('id');
                if ($m) {
                    DB::table('hr_employees')->where('id', $id)->update(['manager_id' => $m]);
                } else {
                    $errors[] = "Reports to \"{$ref}\" not found";
                }
            }
        });
        Storage::disk('local')->delete($path);

        // ERP accounts for the imported employees without one: login = username (or code) or e-mail, random password
        $accounts = [];
        if (! empty($d['create_accounts'])) {
            $role = DB::table('roles')->where('code', 'employee')->value('id');
            foreach (DB::table('hr_employees')->whereIn('id', $imported ?: [0])->whereNull('user_id')->where('status', 'active')->orderBy('name')->get() as $e) {
                $email = $e->email && ! DB::table('users')->whereRaw('lower(email) = lower(?)', [$e->email])->exists() ? strtolower($e->email)
                    : strtolower((string) preg_replace('/[^A-Za-z0-9._-]/', '', $e->username ?: $e->code)) . '@employee.invalid';
                if (DB::table('users')->whereRaw('lower(email) = ?', [$email])->exists()) {
                    $errors[] = "{$e->code}: account not created ({$email} exists)";
                    continue;
                }
                $password = $this->password();
                $this->guardWrite(function () use ($e, $email, $password, $role): void {
                    $user = \App\Models\User::forceCreate(['name' => $e->name, 'email' => $email, 'password' => \Illuminate\Support\Facades\Hash::make($password),
                        'email_verified_at' => now(), 'is_active' => true]);
                    DB::table('hr_employees')->where('id', $e->id)->update(['user_id' => $user->id]);
                    if ($role) {
                        DB::table('user_role')->insertOrIgnore(['user_id' => $user->id, 'role_id' => $role]);
                    }
                });
                $accounts[] = [$e->code, $e->name, $e->username ?: $e->code, str_ends_with($email, '@employee.invalid') ? '' : $email, $password];
            }
            app(\App\Core\Permissions\PermissionService::class)->flush();
        }
        $download = null;
        if ($accounts) {
            $token = (string) Str::uuid();
            $x = new SimpleXlsx('Logins', [14, 30, 18, 32, 16]);
            $x->row(['ERP logins – give each employee only his own line, then delete this file'], 'title');
            $x->header(['Code', 'Name', 'Login (username)', 'or e-mail', 'Password']);
            foreach ($accounts as $a) {
                $x->row($a, 'cell');
            }
            $x->save(Storage::disk('local')->path(self::DIR . "/logins-{$token}.xlsx"));
            session()->put('hr.logins', $token);
            $download = route('hr.import.logins', $token);
        }

        $msg = "Import done: {$stats['added']} added, {$stats['updated']} updated, {$stats['skipped']} skipped" . ($stats['salaries'] ? ", {$stats['salaries']} salaries" : '') . '.';
        if ($errors) {
            $msg .= ' Notes: ' . implode('; ', array_slice($errors, 0, 8)) . (count($errors) > 8 ? ' …' : '');
        }

        if ($accounts) {
            $msg .= ' ' . count($accounts) . ' ERP account(s) created – download the logins and passwords on the Import page (once).';
        }

        return redirect()->route($download ? 'hr.import' : 'hr.employees.index')->with($errors ? 'error' : 'success', $msg);
    }

    /** The logins and passwords of the accounts just created – one download, then the file is deleted. */
    public function logins(string $token): BinaryFileResponse
    {
        abort_unless(session()->get('hr.logins') === $token, 404);
        $path = self::DIR . "/logins-{$token}.xlsx";
        abort_unless(Storage::disk('local')->exists($path), 404);
        session()->forget('hr.logins');

        return response()->download(Storage::disk('local')->path($path), 'ERP_logins.xlsx')->deleteFileAfterSend();
    }

    private function password(): string
    {
        $chars = 'abcdefghjkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        $p = '';
        for ($i = 0; $i < 10; $i++) {
            $p .= $chars[random_int(0, strlen($chars) - 1)];
        }

        return $p;
    }

    /** Empty template with all columns (also a sheet with the allowed values). */
    public function template(): BinaryFileResponse
    {
        $fields = $this->fieldList();
        unset($fields['newcustom']);
        $x = new SimpleXlsx('Employees', array_fill(0, count($fields), 18));
        $x->header(array_values($fields));
        $x->row(array_map(fn ($f) => match ($f) {
            'code' => 'EMP0001', 'first_name' => 'Ravi', 'last_name' => 'Kumar', 'status' => 'active', 'join_date' => '01/04/2024', 'birth_date' => '15/08/1995',
            'gender' => 'male', 'phone' => '9876543210', 'pf_enabled' => 'yes', 'esi_enabled' => 'no', 'pt_enabled' => 'yes', 'attendance_required' => 'yes',
            default => '',
        }, array_keys($fields)), 'muted');
        $tmp = tempnam(sys_get_temp_dir(), 'emp') . '.xlsx';
        $x->save($tmp);

        return response()->download($tmp, 'Employees_import_template.xlsx')->deleteFileAfterSend();
    }

    /** @return array<string, string> field => label (+ salary columns) */
    private function fieldList(): array
    {
        $out = [];
        foreach (EmployeeFields::FIELDS as $f => [$label]) {
            $out[$f] = $label;
        }
        $out['same_address'] = 'Current address = permanent address (Y / N)';
        foreach (DB::table('hr_pay_heads')->where('is_active', true)->whereIn('calc', ['fixed', 'percent'])->orderBy('sort')->get(['code', 'name']) as $h) {
            $out["salary:{$h->code}"] = "Salary: {$h->name} (monthly)";
        }
        foreach ((array) HrSettings::get('employee.custom_fields') as $c) {
            $out['custom:' . $c['key']] = 'Extra field: ' . $c['label'];
        }
        $out['newcustom'] = '+ New extra field (named like the column)';

        return $out;
    }
}
