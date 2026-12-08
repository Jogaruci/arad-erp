<?php

declare(strict_types=1);

namespace Modules\Hr\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Modules\Hr\Services\AttendanceService;
use Modules\Hr\Support\HrSettings;

/**
 * API v1 for attendance devices (token ability "attendance.punch"):
 *   POST /api/v1/hr/punch   {"nfc_uid": "04A1B2C3"}                         NFC reader at the entrance
 *                            {"employee_code": "EMP0001", "latitude": .., "longitude": .., "accuracy": 12}   phone app
 *   optional "at" (ISO 8601) for punches stored offline, "device" (name of the reader / phone)
 */
final class PunchApiController extends Controller
{
    public function store(Request $request, AttendanceService $attendance): JsonResponse
    {
        $d = $request->validate([
            'nfc_uid' => ['nullable', 'string', 'max:64'],
            'employee_code' => ['nullable', 'string', 'max:30'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],
            'accuracy' => ['nullable', 'numeric', 'min:0'],
            'at' => ['nullable', 'date'],
            'device' => ['nullable', 'string', 'max:100'],
        ]);
        $nfc = trim((string) ($d['nfc_uid'] ?? ''));
        $method = $nfc !== '' ? 'nfc' : 'mobile';
        if (! HrSettings::get("attendance.{$method}")) {
            return response()->json(['message' => "Attendance by {$method} is switched off in HR → Settings."], 403);
        }
        $e = $nfc !== ''
            ? DB::table('hr_employees')->whereRaw('upper(nfc_uid) = upper(?)', [$nfc])->first()
            : DB::table('hr_employees')->whereRaw('upper(code) = upper(?)', [trim((string) ($d['employee_code'] ?? ''))])->first();
        if ($e === null || $e->status !== 'active') {
            return response()->json(['message' => 'Unknown card or employee.'], 404);
        }
        $at = isset($d['at']) ? CarbonImmutable::parse($d['at']) : null;
        if ($at && ($at->gt(CarbonImmutable::now()->addMinutes(5)) || $at->lt(CarbonImmutable::now()->subDays(7)))) {
            return response()->json(['message' => 'The time "at" must be within the last 7 days.'], 422);
        }
        $r = $attendance->punch((int) $e->id, $method, [
            'latitude' => isset($d['latitude']) ? (float) $d['latitude'] : null, 'longitude' => isset($d['longitude']) ? (float) $d['longitude'] : null,
            'accuracy' => isset($d['accuracy']) ? (int) round((float) $d['accuracy']) : null, 'at' => $at,
            'device' => $d['device'] ?? null, 'ip' => $request->ip(),
        ], null);

        return response()->json([
            'accepted' => $r['accepted'], 'reason' => $r['reason'],
            'employee' => ['code' => $e->code, 'name' => $e->name],
            'status' => $r['day']->status ?? null,
            'time' => ($at ?? CarbonImmutable::now())->setTimezone(HrSettings::tz())->format('H:i'),
        ], $r['accepted'] ? 200 : 422);
    }
}
