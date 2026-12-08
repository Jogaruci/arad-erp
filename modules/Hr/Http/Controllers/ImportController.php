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
            'fields' => $this->fieldList(),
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
            if ($g !== null && ! isset($used[$g])) {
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
        ]);
        $path = self::DIR . "/{$d['token']}.json";
        abort_unless(Storage::disk('local')->exists($path), 422, 'The uploaded file expired – upload it again.');
        $table = json_decode((string) Storage::disk('local')->get($path), true);
        $fields = array_keys($this->fieldList());
        $map = [];
        foreach ($d['map'] as $i => $f) {
            if ($f !== null && $f !== '' && in_array($f, $fields, true)) {
                $map[(int) $i] = $f;
            }
        }
        if (! in_array('first_name', $map, true)) {
            throw ValidationException::withMessages(['map' => 'Choose the column with the (first) name.']);
        }
        $heads = DB::table('hr_pay_heads')->pluck('id', 'code')->all();

        $stats = ['added' => 0, 'updated' => 0, 'skipped' => 0, 'salaries' => 0];
        $errors = [];
        $managers = [];
        $this->guardWrite(function () use ($table, $map, $d, $heads, $request, &$stats, &$errors, &$managers): void {
            foreach ($table['rows'] as $n => $row) {
                $line = $n + 2;
                $cols = [];
                $salary = [];
                $managerRef = null;
                foreach ($map as $i => $field) {
                    $raw = (string) ($row[$i] ?? '');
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
                    DB::table('hr_employees')->where('id', $existing->id)->update($cols);
                    $id = (int) $existing->id;
                    $stats['updated']++;
                } else {
                    $id = (int) DB::table('hr_employees')->insertGetId($cols + ['created_by' => $this->userId($request)]);
                    $stats['added']++;
                }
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

        $msg = "Import done: {$stats['added']} added, {$stats['updated']} updated, {$stats['skipped']} skipped" . ($stats['salaries'] ? ", {$stats['salaries']} salaries" : '') . '.';
        if ($errors) {
            $msg .= ' Notes: ' . implode('; ', array_slice($errors, 0, 8)) . (count($errors) > 8 ? ' …' : '');
        }

        return redirect()->route('hr.employees.index')->with($errors ? 'error' : 'success', $msg);
    }

    /** Empty template with all columns (also a sheet with the allowed values). */
    public function template(): BinaryFileResponse
    {
        $fields = $this->fieldList();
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
        foreach (DB::table('hr_pay_heads')->where('is_active', true)->whereIn('calc', ['fixed', 'percent'])->orderBy('sort')->get(['code', 'name']) as $h) {
            $out["salary:{$h->code}"] = "Salary: {$h->name} (monthly)";
        }

        return $out;
    }
}
