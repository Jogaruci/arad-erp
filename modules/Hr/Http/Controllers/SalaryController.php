<?php

declare(strict_types=1);

namespace Modules\Hr\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Salary structure of an employee: dated revisions, each with amounts / percents per pay head. */
final class SalaryController extends HrController
{
    public function store(Request $request, string $uuid): RedirectResponse
    {
        $e = $this->employeeByUuid($uuid);
        $data = $this->validated($request);
        if (DB::table('hr_salaries')->where('employee_id', $e->id)->where('effective_from', $data['effective_from'])->exists()) {
            throw ValidationException::withMessages(['effective_from' => 'There is already a salary from this date – change that one.']);
        }
        $this->guardWrite(function () use ($e, $data, $request): void {
            $id = DB::table('hr_salaries')->insertGetId(['employee_id' => $e->id, 'effective_from' => $data['effective_from'], 'note' => $data['note'] ?? null,
                'created_by' => $this->userId($request)]);
            $this->lines($id, $data['lines']);
        });

        return back()->with('success', 'Salary saved.');
    }

    public function update(Request $request, int $id): RedirectResponse
    {
        $s = DB::table('hr_salaries')->where('id', $id)->first();
        abort_if($s === null, 404);
        $data = $this->validated($request) + $request->validate(['version' => ['required', 'integer']]);
        if (DB::table('hr_salaries')->where('employee_id', $s->employee_id)->where('effective_from', $data['effective_from'])->where('id', '<>', $id)->exists()) {
            throw ValidationException::withMessages(['effective_from' => 'There is already a salary from this date.']);
        }
        $this->guardWrite(function () use ($id, $data): void {
            $this->updateVersioned('hr_salaries', $id, (int) $data['version'], ['effective_from' => $data['effective_from'], 'note' => $data['note'] ?? null]);
            DB::table('hr_salary_lines')->where('salary_id', $id)->delete();
            $this->lines($id, $data['lines']);
        });

        return back()->with('success', 'Salary saved. Draft payroll months are updated when recalculated.');
    }

    public function destroy(int $id): RedirectResponse
    {
        DB::table('hr_salaries')->where('id', $id)->delete();

        return back()->with('success', 'Salary revision removed.');
    }

    /** @return array<string, mixed> */
    private function validated(Request $request): array
    {
        return $request->validate([
            'effective_from' => ['required', 'date'],
            'note' => ['nullable', 'string', 'max:500'],
            'lines' => ['array', 'max:100'],
            'lines.*.pay_head_id' => ['required', 'integer', 'exists:hr_pay_heads,id'],
            'lines.*.amount' => ['nullable', 'numeric', 'min:0', 'max:100000000'],
            'lines.*.percent' => ['nullable', 'numeric', 'min:0', 'max:1000'],
        ]);
    }

    /** @param list<array<string, mixed>> $lines */
    private function lines(int $salaryId, array $lines): void
    {
        $seen = [];
        foreach ($lines as $l) {
            $head = (int) $l['pay_head_id'];
            if (isset($seen[$head]) || (($l['amount'] ?? null) === null && ($l['percent'] ?? null) === null)) {
                continue;
            }
            $seen[$head] = true;
            DB::table('hr_salary_lines')->insert(['salary_id' => $salaryId, 'pay_head_id' => $head, 'amount' => $l['amount'] ?? null, 'percent' => $l['percent'] ?? null]);
        }
    }
}
