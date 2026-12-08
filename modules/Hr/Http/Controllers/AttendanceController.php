<?php

declare(strict_types=1);

namespace Modules\Hr\Http\Controllers;

use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Hr\Services\AttendanceService;
use Modules\Hr\Support\HrSettings;

/** Attendance register of a month (all employees × days) and corrections by HR. */
final class AttendanceController extends HrController
{
    public function __construct(private readonly AttendanceService $attendance)
    {
    }

    public function index(Request $request): Response
    {
        $month = $this->month($request->query('month'));
        $end = CarbonImmutable::parse($month)->endOfMonth()->toDateString();
        $dept = $request->query('department') ? (int) $request->query('department') : null;
        $group = $request->query('group') ? (int) $request->query('group') : null;
        $q = trim((string) $request->query('q', ''));

        $employees = DB::table('hr_employees')
            ->where(fn ($w) => $w->where('status', 'active')->orWhere('exit_date', '>=', $month))
            ->where(fn ($w) => $w->whereNull('join_date')->orWhere('join_date', '<=', $end))
            ->when($dept, fn ($w) => $w->where('department_id', $dept))->when($group, fn ($w) => $w->where('group_id', $group))
            ->when($q !== '', fn ($w) => $w->where(fn ($x) => $x->whereRaw('lower(name) LIKE ?', ['%' . mb_strtolower($q) . '%'])->orWhereRaw('lower(code) LIKE ?', ['%' . mb_strtolower($q) . '%'])))
            ->orderBy('name')->limit(300)->get();

        $rows = [];
        foreach ($employees as $e) {
            $days = $this->attendance->days($e, $month, $end);
            $sum = ['present' => 0.0, 'absent' => 0.0, 'leave' => 0.0, 'unpaid' => 0.0, 'late' => 0];
            foreach ($days as $d) {
                $base = preg_replace('/^[A-Za-z0-9_-]+\+/', '', $d['code']) ?? '';
                $sum['present'] += in_array($base, ['P', 'L', 'OD', 'WFH'], true) ? 1 - $d['leave_portion'] : ($base === 'HD' ? 0.5 : 0);
                $sum['absent'] += $base === 'A' ? 1 - $d['leave_portion'] : 0;
                $sum['leave'] += $d['leave_portion'];
                $sum['unpaid'] += $d['unpaid'];
                $sum['late'] += $base === 'L' ? 1 : 0;
            }
            $rows[] = ['uuid' => $e->uuid, 'code' => $e->code, 'name' => $e->name, 'days' => array_map(fn ($d) => [
                'c' => $d['code'], 't' => $d['label'], 'u' => $d['unpaid'], 'col' => $d['color'], 'm' => $d['manual'], 'in' => $d['in'], 'out' => $d['out']], $days),
                'sum' => $sum];
        }

        return Inertia::render('hr/Attendance', [
            'month' => substr($month, 0, 7),
            'rows' => $rows,
            'filters' => ['department' => $dept, 'group' => $group, 'q' => $q],
            'options' => $this->options(false),
            'absentIsLop' => (bool) HrSettings::get('payroll.absent_is_lop'),
            'today' => CarbonImmutable::now(HrSettings::tz())->toDateString(),
            'can' => ['manage' => $request->user()->can('hr.attendance.manage')],
        ]);
    }

    /** Punches and the row of one day (JSON for the correction dialog). */
    public function day(string $uuid, string $date): JsonResponse
    {
        $e = $this->employeeByUuid($uuid);
        abort_unless(preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1, 404);
        $tz = HrSettings::tz();
        $from = CarbonImmutable::parse($date, $tz)->startOfDay()->utc()->toDateTimeString() . '+00';
        $to = CarbonImmutable::parse($date, $tz)->startOfDay()->addDay()->utc()->toDateTimeString() . '+00';
        $row = DB::table('hr_attendance')->where('employee_id', $e->id)->where('date', $date)->first();

        return response()->json([
            'row' => $row ? ['status' => $row->status, 'is_manual' => (bool) $row->is_manual, 'note' => $row->note, 'version' => $row->version,
                'in' => $row->first_in ? CarbonImmutable::parse($row->first_in)->setTimezone($tz)->format('H:i') : null,
                'out' => $row->last_out ? CarbonImmutable::parse($row->last_out)->setTimezone($tz)->format('H:i') : null,
                'worked' => $row->worked_minutes, 'late' => $row->late_minutes] : null,
            'punches' => DB::table('hr_attendance_punches as p')->leftJoin('hr_work_locations as l', 'l.id', '=', 'p.location_id')->leftJoin('users as u', 'u.id', '=', 'p.created_by')
                ->where('p.employee_id', $e->id)->where('p.at', '>=', $from)->where('p.at', '<', $to)->orderBy('p.at')
                ->get(['p.at', 'p.method', 'p.accepted', 'p.reason', 'p.distance_m', 'l.name as location', 'p.latitude', 'p.longitude', 'u.name as by'])
                ->map(function ($p) use ($tz) {
                    $p->at = CarbonImmutable::parse($p->at)->setTimezone($tz)->format('H:i:s');

                    return $p;
                }),
        ]);
    }

    public function update(Request $request, string $uuid, string $date): RedirectResponse
    {
        $e = $this->employeeByUuid($uuid);
        abort_unless(preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1, 404);
        $d = $request->validate([
            'status' => ['nullable', Rule::in(['present', 'late', 'half_day', 'absent', 'on_duty', 'work_from_home'])],
            'in' => ['nullable', 'date_format:H:i'],
            'out' => ['nullable', 'date_format:H:i'],
            'note' => ['nullable', 'string', 'max:300'],
        ]);
        $tz = HrSettings::tz();
        $this->guardWrite(function () use ($e, $date, $d, $tz, $request): void {
            if (($d['status'] ?? null) === null) {              // back to automatic (from punches)
                DB::table('hr_attendance')->where('employee_id', $e->id)->where('date', $date)->delete();
                $this->attendance->rebuild((int) $e->id, $date);

                return;
            }
            $in = $d['in'] ?? null ? CarbonImmutable::parse("{$date} {$d['in']}", $tz) : null;
            $out = $d['out'] ?? null ? CarbonImmutable::parse("{$date} {$d['out']}", $tz) : null;
            $row = [
                'status' => $d['status'], 'is_manual' => true, 'note' => $d['note'] ?? null, 'updated_by' => $this->userId($request),
                'first_in' => $in ? $in->utc()->toDateTimeString() . '+00' : null, 'last_out' => $out ? $out->utc()->toDateTimeString() . '+00' : null,
                'worked_minutes' => $in && $out ? max(0, (int) round($in->diffInMinutes($out))) : null,
            ];
            if (DB::table('hr_attendance')->where('employee_id', $e->id)->where('date', $date)->exists()) {
                DB::table('hr_attendance')->where('employee_id', $e->id)->where('date', $date)->update($row);
            } else {
                DB::table('hr_attendance')->insert($row + ['employee_id' => $e->id, 'date' => $date]);
            }
            DB::table('hr_attendance_punches')->insert(['employee_id' => $e->id, 'at' => now(), 'method' => 'manual', 'accepted' => false,
                'reason' => 'Corrected by HR: ' . $d['status'] . ($d['note'] ?? null ? ' – ' . $d['note'] : '') . " (day {$date})", 'created_by' => $this->userId($request)]);
        });

        return back()->with('success', 'Attendance saved.');
    }

    /** Mark the whole month for many employees (e.g. present every working day) – only empty days are filled. */
    public function bulk(Request $request): RedirectResponse
    {
        $d = $request->validate([
            'employees' => ['required', 'array', 'min:1', 'max:500'], 'employees.*' => ['uuid'],
            'from' => ['required', 'date'], 'to' => ['required', 'date', 'after_or_equal:from'],
            'status' => ['required', Rule::in(['present', 'on_duty', 'work_from_home', 'absent'])],
        ]);
        abort_if(CarbonImmutable::parse($d['from'])->diffInDays(CarbonImmutable::parse($d['to'])) > 62, 422, 'At most two months at once.');
        $n = 0;
        $calendar = app(\Modules\Hr\Services\HrCalendar::class);
        $this->guardWrite(function () use ($d, $calendar, $request, &$n): void {
            foreach (DB::table('hr_employees')->whereIn('uuid', $d['employees'])->get() as $e) {
                foreach ($calendar->days((int) $e->id, $d['from'], $d['to']) as $date => $c) {
                    if ($c['kind'] !== 'work' || ($e->join_date && $e->join_date > $date) || ($e->exit_date && $e->exit_date < $date)
                        || DB::table('hr_attendance')->where('employee_id', $e->id)->where('date', $date)->exists()
                        || DB::table('hr_leave_days')->where('employee_id', $e->id)->where('date', $date)->where('portion', 1)->exists()) {
                        continue;
                    }
                    DB::table('hr_attendance')->insert(['employee_id' => $e->id, 'date' => $date, 'status' => $d['status'], 'is_manual' => true,
                        'note' => 'Bulk entry', 'updated_by' => $this->userId($request)]);
                    $n++;
                }
            }
        });

        return back()->with('success', "{$n} day(s) filled.");
    }
}
