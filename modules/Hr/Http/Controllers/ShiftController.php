<?php

declare(strict_types=1);

namespace Modules\Hr\Http\Controllers;

use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Hr\Services\HrCalendar;

/** Work shifts: who works which shift from when (one employee or a whole group), and the roster of a month. */
final class ShiftController extends HrController
{
    public function index(Request $request, HrCalendar $calendar): Response
    {
        $month = $this->month($request->query('month'));
        $end = CarbonImmutable::parse($month)->endOfMonth()->toDateString();
        $group = $request->query('group') ? (int) $request->query('group') : null;
        $dept = $request->query('department') ? (int) $request->query('department') : null;

        $employees = DB::table('hr_employees')->where('status', 'active')
            ->when($group, fn ($q) => $q->where('group_id', $group))->when($dept, fn ($q) => $q->where('department_id', $dept))
            ->orderBy('name')->limit(400)->get(['id', 'uuid', 'code', 'name', 'group_id']);
        $roster = [];
        foreach ($employees as $e) {
            $days = $calendar->days((int) $e->id, $month, $end);
            $roster[] = ['uuid' => $e->uuid, 'code' => $e->code, 'name' => $e->name,
                'days' => array_map(fn ($d) => ['shift' => $d['shift']?->id, 'off' => $d['kind'] !== 'work', 'holiday' => $d['holiday']], $days)];
        }

        return Inertia::render('hr/Shifts', [
            'month' => substr($month, 0, 7),
            'roster' => $roster,
            'assignments' => DB::table('hr_shift_assignments as a')->join('hr_shifts as s', 's.id', '=', 'a.shift_id')
                ->leftJoin('hr_employees as e', 'e.id', '=', 'a.employee_id')->leftJoin('hr_groups as g', 'g.id', '=', 'a.group_id')
                ->where(fn ($q) => $q->whereNull('a.date_to')->orWhere('a.date_to', '>=', CarbonImmutable::now()->subMonths(3)->toDateString()))
                ->orderByDesc('a.date_from')->limit(500)
                ->get(['a.id', 'a.date_from', 'a.date_to', 'a.note', 's.name as shift', 's.color', 'e.name as employee', 'e.code', 'g.name as group']),
            'filters' => ['group' => $group, 'department' => $dept],
            'options' => $this->options(),
            'can' => ['manage' => $request->user()->can('hr.attendance.manage')],
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $d = $request->validate([
            'shift_id' => ['required', 'integer', 'exists:hr_shifts,id'],
            'target' => ['required', Rule::in(['employees', 'groups'])],
            'employee_ids' => ['required_if:target,employees', 'array', 'max:500'],
            'employee_ids.*' => ['integer', 'exists:hr_employees,id'],
            'group_ids' => ['required_if:target,groups', 'array', 'max:100'],
            'group_ids.*' => ['integer', 'exists:hr_groups,id'],
            'date_from' => ['required', 'date'],
            'date_to' => ['nullable', 'date', 'after_or_equal:date_from'],
            'note' => ['nullable', 'string', 'max:300'],
        ]);
        $ids = $d['target'] === 'employees' ? $d['employee_ids'] : $d['group_ids'];
        $col = $d['target'] === 'employees' ? 'employee_id' : 'group_id';
        $this->guardWrite(function () use ($ids, $col, $d, $request): void {
            foreach (array_unique(array_map('intval', $ids)) as $id) {
                DB::table('hr_shift_assignments')->insert([$col => $id, 'shift_id' => $d['shift_id'], 'date_from' => $d['date_from'],
                    'date_to' => $d['date_to'] ?? null, 'note' => $d['note'] ?? null, 'created_by' => $this->userId($request)]);
            }
        });

        return back()->with('success', count($ids) . ' assignment(s) saved.');
    }

    public function update(Request $request, int $id): RedirectResponse
    {
        $d = $request->validate(['date_to' => ['nullable', 'date']]);
        $a = DB::table('hr_shift_assignments')->where('id', $id)->first();
        abort_if($a === null, 404);
        if (($d['date_to'] ?? null) && $d['date_to'] < $a->date_from) {
            return back()->withErrors(['date_to' => 'The end is before the start.']);
        }
        DB::table('hr_shift_assignments')->where('id', $id)->update(['date_to' => $d['date_to'] ?? null]);

        return back();
    }

    public function destroy(int $id): RedirectResponse
    {
        DB::table('hr_shift_assignments')->where('id', $id)->delete();

        return back()->with('success', 'Assignment removed.');
    }
}
