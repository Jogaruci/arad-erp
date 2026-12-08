<?php

declare(strict_types=1);

namespace Modules\Hr\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Modules\Hr\Support\HrSettings;

/**
 * Attendance: punches (web, phone app, NFC, manual) → one row per day with status present / late / half day / absent,
 * checked against the shift (accepted window, grace, late limits) and the work locations (GPS radius).
 */
final class AttendanceService
{
    public function __construct(private readonly HrCalendar $calendar)
    {
    }

    /**
     * Records a punch. Returns the punch row (accepted or not, with the reason) and the day row.
     *
     * @param array{latitude?: ?float, longitude?: ?float, accuracy?: ?int, device?: ?string, ip?: ?string, direction?: string, at?: ?CarbonImmutable, note?: ?string} $data
     * @return array{accepted: bool, reason: ?string, day: ?object, distance: ?int, location: ?string}
     */
    public function punch(int $employeeId, string $method, array $data, ?int $userId): array
    {
        $tz = HrSettings::tz();
        $at = ($data['at'] ?? null) ?: CarbonImmutable::now($tz);
        $at = $at->setTimezone($tz);
        $lat = $data['latitude'] ?? null;
        $lng = $data['longitude'] ?? null;
        $accepted = true;
        $reason = $data['note'] ?? null;

        // location
        $mode = in_array($method, ['web', 'mobile'], true) ? (string) HrSettings::get('attendance.web_location') : 'off';
        [$locationId, $distance, $locationName] = $this->nearestLocation($lat, $lng);
        if ($mode === 'required') {
            if ($lat === null || $lng === null) {
                [$accepted, $reason] = [false, 'Location not available – allow location access in the browser / phone.'];
            } elseif ($locationId === null || $distance === null || $distance > $this->radius($locationId)) {
                [$accepted, $reason] = [false, 'Not at a work location' . ($distance !== null ? " ({$distance} m from {$locationName})" : '') . '.'];
            }
        }

        // shift window: not earlier than start − early_in_minutes
        $date = $at->toDateString();
        $shift = $this->calendar->shiftFor($employeeId, $date);
        if ($accepted && $shift && $method !== 'manual') {
            $start = CarbonImmutable::parse("{$date} {$shift->start_time}", $tz);
            $firstToday = $this->punchesOn($employeeId, $date)->isEmpty();
            if ($firstToday && $at->lt($start->subMinutes((int) $shift->early_in_minutes))) {
                [$accepted, $reason] = [false, 'Too early – the shift starts at ' . substr((string) $shift->start_time, 0, 5) . '.'];
            }
        }

        DB::table('hr_attendance_punches')->insert([
            'employee_id' => $employeeId, 'at' => $at->utc()->toDateTimeString() . '+00', 'method' => $method, 'direction' => $data['direction'] ?? 'auto',
            'latitude' => $lat, 'longitude' => $lng, 'accuracy_m' => $data['accuracy'] ?? null, 'location_id' => $locationId, 'distance_m' => $distance,
            'accepted' => $accepted, 'reason' => $reason, 'device' => isset($data['device']) ? mb_substr((string) $data['device'], 0, 200) : null,
            'ip' => $data['ip'] ?? null, 'created_by' => $userId,
        ]);
        $day = $accepted ? $this->rebuild($employeeId, $date) : null;

        return ['accepted' => $accepted, 'reason' => $reason, 'day' => $day, 'distance' => $distance, 'location' => $locationName];
    }

    /** Rebuilds the day row from the accepted punches (rows entered by hand stay). */
    public function rebuild(int $employeeId, string $date): ?object
    {
        $existing = DB::table('hr_attendance')->where('employee_id', $employeeId)->where('date', $date)->first();
        if ($existing && $existing->is_manual) {
            return $existing;
        }
        $tz = HrSettings::tz();
        $punches = $this->punchesOn($employeeId, $date);
        if ($punches->isEmpty()) {
            if ($existing) {
                DB::table('hr_attendance')->where('id', $existing->id)->delete();
            }

            return null;
        }
        $shift = $this->calendar->shiftFor($employeeId, $date);
        $in = CarbonImmutable::parse($punches->first()->at)->setTimezone($tz);
        $out = $punches->count() > 1 ? CarbonImmutable::parse($punches->last()->at)->setTimezone($tz) : null;
        $worked = $out ? max(0, (int) round($in->diffInMinutes($out)) - ($shift ? (int) $shift->break_minutes : 0)) : null;
        [$status, $late] = $this->status($shift, $date, $in, $worked);

        $row = ['shift_id' => $shift?->id, 'first_in' => $in->utc()->toDateTimeString() . '+00', 'last_out' => $out?->utc()->toDateTimeString() . ($out ? '+00' : ''),
            'worked_minutes' => $worked, 'late_minutes' => $late, 'status' => $status];
        if ($out === null) {
            $row['last_out'] = null;
        }
        if ($existing) {
            DB::table('hr_attendance')->where('id', $existing->id)->update($row);
        } else {
            DB::table('hr_attendance')->insert($row + ['employee_id' => $employeeId, 'date' => $date]);
        }

        return DB::table('hr_attendance')->where('employee_id', $employeeId)->where('date', $date)->first();
    }

    /** @return array{string, int} status and late minutes */
    public function status(?object $shift, string $date, CarbonImmutable $in, ?int $worked): array
    {
        if ($shift === null) {
            return ['present', 0];
        }
        $start = CarbonImmutable::parse("{$date} {$shift->start_time}", HrSettings::tz());
        $late = max(0, (int) floor($start->diffInMinutes($in, false)));
        $status = match (true) {
            $late <= (int) $shift->grace_minutes => 'present',
            $late <= (int) $shift->half_day_after_min => 'late',
            $late <= (int) $shift->absent_after_min => 'half_day',
            default => 'absent',
        };
        if ($worked !== null && $shift->min_hours_full !== null && in_array($status, ['present', 'late'], true) && $worked < (float) $shift->min_hours_full * 60) {
            $status = 'half_day';
        }

        return [$status, $late];
    }

    /** @return \Illuminate\Support\Collection<int, object> */
    public function punchesOn(int $employeeId, string $date)
    {
        $tz = HrSettings::tz();
        $from = CarbonImmutable::parse($date, $tz)->startOfDay()->utc();
        $to = $from->addDay();

        return DB::table('hr_attendance_punches')->where('employee_id', $employeeId)->where('accepted', true)
            ->where('at', '>=', $from->toDateTimeString() . '+00')->where('at', '<', $to->toDateTimeString() . '+00')
            ->orderBy('at')->get(['id', 'at', 'method']);
    }

    /**
     * Day codes of a period for the register and payroll.
     * code: P present, L late, HD half day, A absent, OD on duty, WFH, H holiday, WO weekly off, leave code (CL, SL, …),
     * '-' no attendance record (paid unless "absent = loss of pay" is set),
     * '' = future / no data, NE = not employed; unpaid = part of the day without pay.
     *
     * @return array<string, array{code: string, label: string, paid: float, unpaid: float, leave: ?string, leave_portion: float, color: ?string, manual: bool, in: ?string, out: ?string}>
     */
    public function days(object $employee, string $from, string $to, ?bool $absentIsLop = null): array
    {
        $tz = HrSettings::tz();
        $today = CarbonImmutable::now($tz)->toDateString();
        $absentIsLop ??= (bool) HrSettings::get('payroll.absent_is_lop');
        $calendar = $this->calendar->days((int) $employee->id, $from, $to);
        $att = DB::table('hr_attendance')->where('employee_id', $employee->id)->whereBetween('date', [$from, $to])->get()->keyBy('date');
        $leave = DB::table('hr_leave_days as d')->join('hr_leave_types as t', 't.id', '=', 'd.leave_type_id')
            ->join('hr_leave_requests as r', 'r.id', '=', 'd.request_id')->where('r.status', 'approved')
            ->where('d.employee_id', $employee->id)->whereBetween('d.date', [$from, $to])
            ->get(['d.date', 'd.portion', 't.code', 't.is_paid', 't.color'])->groupBy('date');

        $out = [];
        foreach ($calendar as $date => $c) {
            $employed = (! $employee->join_date || $employee->join_date <= $date) && (! $employee->exit_date || $employee->exit_date >= $date);
            $d = ['code' => '', 'label' => '', 'paid' => 0.0, 'unpaid' => 0.0, 'leave' => null, 'leave_portion' => 0.0, 'color' => null, 'manual' => false, 'in' => null, 'out' => null];
            if (! $employed) {
                $out[$date] = ['code' => 'NE', 'label' => 'Not employed', 'unpaid' => 1.0] + $d;
                continue;
            }
            $a = $att[$date] ?? null;
            if ($a) {
                $d['in'] = $a->first_in ? CarbonImmutable::parse($a->first_in)->setTimezone($tz)->format('H:i') : null;
                $d['out'] = $a->last_out ? CarbonImmutable::parse($a->last_out)->setTimezone($tz)->format('H:i') : null;
                $d['manual'] = (bool) $a->is_manual;
            }
            $leaveRows = $leave[$date] ?? collect();
            $leavePortion = min(1.0, (float) $leaveRows->sum('portion'));
            $leaveUnpaid = (float) $leaveRows->where('is_paid', false)->sum('portion');
            if ($leavePortion > 0) {
                $first = $leaveRows->first();
                $d['leave'] = $first->code;
                $d['leave_portion'] = $leavePortion;
                $d['color'] = $first->color;
            }

            if ($leavePortion >= 1) {                                // full day leave (also on a holiday with sandwich)
                $d['code'] = $leaveRows->pluck('code')->unique()->implode('/');
                $d['label'] = 'Leave';
                $d['unpaid'] = min(1.0, $leaveUnpaid);
                $d['paid'] = 1.0 - $d['unpaid'];
            } elseif ($c['kind'] === 'holiday') {
                $d = array_merge($d, ['code' => 'H', 'label' => (string) $c['holiday'], 'paid' => 1.0]);
            } elseif ($c['kind'] === 'weekly_off') {
                $d = array_merge($d, ['code' => 'WO', 'label' => 'Weekly off', 'paid' => 1.0]);
            } else {
                $rest = 1.0 - $leavePortion;                         // the part of the day not on leave
                $status = $a?->status;
                [$code, $label, $restPaid] = match ($status) {
                    'present' => ['P', 'Present', 1.0],
                    'late' => ['L', 'Late', 1.0],
                    'on_duty' => ['OD', 'On duty', 1.0],
                    'work_from_home' => ['WFH', 'Work from home', 1.0],
                    'half_day' => ['HD', 'Half day', 0.5],
                    'absent' => ['A', 'Absent', 0.0],
                    default => $date > $today || ! $employee->attendance_required
                        ? ['', '', 1.0]
                        : ($absentIsLop ? ['A', 'Absent (no attendance)', 0.0] : ['-', 'No attendance record', 1.0]),
                };
                if (! $absentIsLop) {
                    $restPaid = 1.0;                                 // attendance does not reduce pay (HR setting)
                }
                if ($leavePortion > 0) {
                    $code = $d['leave'] . ($code !== '' ? "+{$code}" : '');
                    if ($status === 'half_day') {
                        $restPaid = 1.0;                             // half day leave + half day worked = full day
                    }
                }
                $d['code'] = $code;
                $d['label'] = $label;
                $d['unpaid'] = round($leaveUnpaid + $rest * (1.0 - $restPaid), 2);
                $d['paid'] = round(1.0 - $d['unpaid'], 2);
            }
            $out[$date] = $d;
        }

        return $out;
    }

    /** @return array{?int, ?int, ?string} location id, distance in metres, name */
    private function nearestLocation(?float $lat, ?float $lng): array
    {
        if ($lat === null || $lng === null) {
            return [null, null, null];
        }
        $best = [null, null, null];
        foreach (DB::table('hr_work_locations')->where('is_active', true)->whereNotNull('latitude')->whereNotNull('longitude')->get() as $l) {
            $dist = (int) round(self::distance($lat, $lng, (float) $l->latitude, (float) $l->longitude));
            if ($best[1] === null || $dist < $best[1]) {
                $best = [(int) $l->id, $dist, $l->name];
            }
        }

        return $best;
    }

    private function radius(int $locationId): int
    {
        return (int) DB::table('hr_work_locations')->where('id', $locationId)->value('radius_m');
    }

    /** Haversine, metres. */
    public static function distance(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $r = 6371000;
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;

        return 2 * $r * asin(min(1, sqrt($a)));
    }
}
