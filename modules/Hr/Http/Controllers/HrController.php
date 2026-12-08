<?php

declare(strict_types=1);

namespace Modules\Hr\Http\Controllers;

use App\Core\Http\Concerns\HandlesDatabaseWrites;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Modules\Hr\Support\HrAccess;

/** Shared helpers of the HR controllers. */
abstract class HrController extends Controller
{
    use HandlesDatabaseWrites;

    protected function employeeByUuid(string $uuid): object
    {
        $e = DB::table('hr_employees')->where('uuid', $uuid)->first();
        abort_if($e === null, 404);

        return $e;
    }

    /** The employee record of the logged-in user (403 without one). */
    protected function me(Request $request): object
    {
        $e = HrAccess::employee($request->user());
        abort_if($e === null, 403, 'Your user account is not linked to an employee. Ask HR to link it.');

        return $e;
    }

    /** Options for the selects. @return array<string, mixed> */
    protected function options(bool $withEmployees = true): array
    {
        $list = fn (string $t) => DB::table($t)->orderBy('sort')->orderBy('name')->get(['id', 'name', 'is_active']);

        return [
            'departments' => $list('hr_departments'),
            'positions' => DB::table('hr_positions')->orderBy('sort')->orderBy('name')->get(['id', 'name', 'is_active', 'department_id']),
            'groups' => $list('hr_groups'),
            'experienceLevels' => $list('hr_experience_levels'),
            'employmentTypes' => $list('hr_employment_types'),
            'workLocations' => $list('hr_work_locations'),
            'documentTypes' => $list('hr_document_types'),
            'shifts' => DB::table('hr_shifts')->orderBy('sort')->orderBy('name')->get(['id', 'name', 'is_active', 'start_time', 'end_time', 'color', 'is_default']),
            'employees' => $withEmployees ? DB::table('hr_employees')->orderByRaw("status = 'active' DESC")->orderBy('name')
                ->get(['id', 'uuid', 'code', 'name', 'status', 'department_id']) : [],
        ];
    }

    /** First day of the month from "2026-11" / a date; default = this month. */
    protected function month(?string $value): string
    {
        if ($value && preg_match('/^(\d{4})-(\d{2})/', $value, $m) && (int) $m[2] >= 1 && (int) $m[2] <= 12) {
            return sprintf('%04d-%02d-01', (int) $m[1], (int) $m[2]);
        }

        return now(\Modules\Hr\Support\HrSettings::tz())->startOfMonth()->toDateString();
    }

    protected function userId(Request $request): int
    {
        return (int) $request->user()->id;
    }
}
