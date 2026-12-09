<?php

declare(strict_types=1);

namespace Modules\Hr\Http\Controllers;

use App\Core\Support\Settings;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Hr\Services\AttendanceService;
use Modules\Hr\Services\HrCalendar;
use Modules\Hr\Support\HrSettings;
use Modules\Hr\Support\QrCode;

/**
 * Phone app for Check in / Check out (installable web app at /attend).
 * A phone is connected once (login + password, or a one-time QR / code from My HR) and keeps its own token –
 * it stays connected until the employee or HR disconnects it. Location is read only at the moment of Check in / out.
 */
final class AttendAppController extends HrController
{
    private const PAIR_MINUTES = 10;
    private const ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    public function __construct(private readonly AttendanceService $attendance, private readonly HrCalendar $calendar)
    {
    }

    /** The app page (no ERP session needed – the app uses its own token). */
    public function page(): Response
    {
        $company = Settings::company();

        return Inertia::render('hr/Attend', [
            'company' => (string) (($company['name'] ?? '') ?: config('erp.company_name')),
            'enabled' => (bool) HrSettings::get('attendance.mobile'),
        ]);
    }

    // ------------------------------------------------------------------ connecting a phone

    public function login(Request $request): JsonResponse
    {
        $d = $request->validate(['login' => ['required', 'string', 'max:255'], 'password' => ['required', 'string', 'max:255'], 'device' => ['nullable', 'string', 'max:100']]);
        $key = 'attend-login|' . Str::lower(trim($d['login'])) . '|' . $request->ip();
        if (RateLimiter::tooManyAttempts($key, 5)) {
            return response()->json(['message' => 'Too many attempts. Try again in ' . RateLimiter::availableIn($key) . ' s.'], 429);
        }
        $login = trim($d['login']);
        if (! str_contains($login, '@') && app()->bound('erp.login.resolver')) {
            $login = (string) (app('erp.login.resolver')($login) ?? $login);
        }
        $user = DB::table('users')->whereRaw('lower(email) = lower(?)', [$login])->whereNull('deleted_at')->first();
        if ($user === null || ! Hash::check($d['password'], (string) $user->password)) {
            RateLimiter::hit($key, 300);

            return response()->json(['message' => 'Wrong ID or password.'], 422);
        }
        RateLimiter::clear($key);
        if (! $user->is_active) {
            return response()->json(['message' => 'Your account is blocked.'], 403);
        }
        $e = DB::table('hr_employees')->where('user_id', $user->id)->first();
        if ($e === null) {
            return response()->json(['message' => 'Your account is not linked to an employee. Ask HR.'], 403);
        }

        return $this->connect($request, $e, $d['device'] ?? null);
    }

    public function pair(Request $request): JsonResponse
    {
        $d = $request->validate(['code' => ['required', 'string', 'max:20'], 'device' => ['nullable', 'string', 'max:100']]);
        $code = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $d['code']));
        $key = 'attend-pair|' . $request->ip();
        if (RateLimiter::tooManyAttempts($key, 10)) {
            return response()->json(['message' => 'Too many attempts. Try again in ' . RateLimiter::availableIn($key) . ' s.'], 429);
        }
        $row = DB::table('hr_app_pair_codes')->where('code_hash', hash('sha256', $code))->first();
        if ($row === null || $row->used_at !== null || strtotime((string) $row->expires_at) < time()) {
            RateLimiter::hit($key, 600);

            return response()->json(['message' => $row === null ? 'Unknown code.' : 'This code was already used or has expired. Make a new one in My HR.'], 422);
        }
        DB::table('hr_app_pair_codes')->where('id', $row->id)->update(['used_at' => now()]);
        $e = DB::table('hr_employees')->where('id', $row->employee_id)->first();

        return $this->connect($request, $e, $d['device'] ?? null);
    }

    private function connect(Request $request, ?object $e, ?string $device): JsonResponse
    {
        if ($e === null || $e->status !== 'active') {
            return response()->json(['message' => 'This employee is not active.'], 403);
        }
        if (! HrSettings::get('attendance.mobile')) {
            return response()->json(['message' => 'The phone app is switched off in HR settings.'], 403);
        }
        $token = Str::random(64);
        DB::table('hr_app_devices')->insert([
            'employee_id' => $e->id, 'user_id' => $e->user_id, 'name' => mb_substr(trim((string) $device) ?: self::deviceName((string) $request->userAgent()), 0, 100),
            'token_hash' => hash('sha256', $token), 'last_used_at' => now(), 'last_ip' => $request->ip(),
        ]);

        return response()->json(['token' => $token] + $this->state($e));
    }

    // ------------------------------------------------------------------ the app

    public function me(Request $request): JsonResponse
    {
        [$e] = $this->device($request);

        return response()->json($this->state($e));
    }

    public function punch(Request $request): JsonResponse
    {
        [$e, $dev] = $this->device($request);
        $d = $request->validate([
            'direction' => ['required', 'in:in,out'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90'], 'longitude' => ['nullable', 'numeric', 'between:-180,180'],
            'accuracy' => ['nullable', 'numeric', 'min:0'], 'location_error' => ['nullable', 'string', 'max:200'],
        ]);
        $state = $this->state($e);
        if ($d['direction'] === 'in' && $state['checked_in']) {
            return response()->json(['message' => 'You are already checked in (since ' . $state['since'] . ').'] + $state, 409);
        }
        if ($d['direction'] === 'out' && ! $state['checked_in']) {
            return response()->json(['message' => 'You are not checked in.'] + $state, 409);
        }
        $hasLoc = isset($d['latitude'], $d['longitude']);
        $r = DB::transaction(fn () => $this->attendance->punch((int) $e->id, 'mobile', [
            'latitude' => $hasLoc ? (float) $d['latitude'] : null, 'longitude' => $hasLoc ? (float) $d['longitude'] : null,
            'accuracy' => isset($d['accuracy']) ? (int) round((float) $d['accuracy']) : null,
            'direction' => $d['direction'],
            'note' => $hasLoc ? null : 'No location from the phone' . (! empty($d['location_error']) ? ': ' . $d['location_error'] : '') . '.',
            'device' => 'App: ' . $dev->name, 'ip' => $request->ip(),
        ], $e->user_id ? (int) $e->user_id : null));
        $state = $this->state($e);
        if (! $r['accepted']) {
            return response()->json(['message' => 'Not recorded: ' . $r['reason']] + $state, 422);
        }
        $time = CarbonImmutable::now(HrSettings::tz())->format('H:i');
        $where = $r['location'] ? " ({$r['location']}" . ($r['distance'] !== null ? ", {$r['distance']} m" : '') . ')' : '';

        return response()->json(['message' => ($d['direction'] === 'in' ? 'Checked in at ' : 'Checked out at ') . $time . $where . '.'] + $state);
    }

    public function logout(Request $request): JsonResponse
    {
        [, $dev] = $this->device($request);
        DB::table('hr_app_devices')->where('id', $dev->id)->update(['revoked_at' => now()]);

        return response()->json(['message' => 'Disconnected.']);
    }

    // ------------------------------------------------------------------ My HR: pairing code and connected phones

    public function pairCode(Request $request): JsonResponse
    {
        $e = $this->me($request);
        abort_unless((bool) HrSettings::get('attendance.mobile'), 403, 'The phone app is switched off in HR settings.');
        $code = '';
        for ($i = 0; $i < 8; $i++) {
            $code .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
        }
        DB::table('hr_app_pair_codes')->where('employee_id', $e->id)->whereNull('used_at')->delete();
        DB::table('hr_app_pair_codes')->where('expires_at', '<', now()->subDay())->delete();
        DB::table('hr_app_pair_codes')->insert(['employee_id' => $e->id, 'code_hash' => hash('sha256', $code), 'expires_at' => now()->addMinutes(self::PAIR_MINUTES)]);
        $url = url('/attend') . '#pair=' . $code;

        return response()->json([
            'code' => substr($code, 0, 4) . '-' . substr($code, 4),
            'url' => $url,
            'app' => url('/attend'),
            'minutes' => self::PAIR_MINUTES,
            'qr' => array_map(fn ($row) => implode('', array_map(fn ($b) => $b ? '1' : '0', $row)), QrCode::matrix($url, 'M')),
        ]);
    }

    public function deviceDestroy(Request $request, string $uuid): RedirectResponse
    {
        $e = $this->me($request);
        DB::table('hr_app_devices')->where('uuid', $uuid)->where('employee_id', $e->id)->whereNull('revoked_at')->update(['revoked_at' => now()]);

        return back()->with('success', 'The phone is disconnected.');
    }

    /** HR: disconnect a phone of any employee. */
    public function deviceDestroyHr(string $uuid): RedirectResponse
    {
        DB::table('hr_app_devices')->where('uuid', $uuid)->whereNull('revoked_at')->update(['revoked_at' => now()]);

        return back()->with('success', 'The phone is disconnected.');
    }

    /** @return list<array<string, mixed>> */
    public static function devices(int $employeeId): array
    {
        return DB::table('hr_app_devices')->where('employee_id', $employeeId)->whereNull('revoked_at')->orderByDesc('last_used_at')
            ->get(['uuid', 'name', 'created_at', 'last_used_at'])->map(fn ($d) => (array) $d)->all();
    }

    // ------------------------------------------------------------------ helpers

    /** @return array{object, object} employee and device of the bearer token (aborts with 401 / 403 as JSON) */
    private function device(Request $request): array
    {
        $plain = (string) $request->bearerToken();
        $dev = $plain !== '' ? DB::table('hr_app_devices')->where('token_hash', hash('sha256', $plain))->whereNull('revoked_at')->first() : null;
        if ($dev === null) {
            abort(response()->json(['message' => 'This phone is not connected (or was disconnected). Connect it again.'], 401));
        }
        $e = DB::table('hr_employees')->where('id', $dev->employee_id)->first();
        $user = $dev->user_id ? DB::table('users')->where('id', $dev->user_id)->first() : null;
        if ($e === null || $e->status !== 'active' || ($user !== null && ! $user->is_active)) {
            abort(response()->json(['message' => 'Your employee record or account is not active. Ask HR.'], 401));
        }
        if (! HrSettings::get('attendance.mobile')) {
            abort(response()->json(['message' => 'The phone app is switched off in HR settings.'] + $this->state($e), 403));
        }
        if ($dev->last_used_at === null || strtotime((string) $dev->last_used_at) < time() - 60) {
            DB::table('hr_app_devices')->where('id', $dev->id)->update(['last_used_at' => now(), 'last_ip' => $request->ip()]);
        }
        if ($user !== null) {
            DB::select("SELECT set_config('erp.user_id', ?, false), set_config('erp.ip', ?, false)", [(string) $user->id, (string) $request->ip()]);
        }

        return [$e, $dev];
    }

    /** @return array<string, mixed> */
    private function state(object $e): array
    {
        $tz = HrSettings::tz();
        $now = CarbonImmutable::now($tz);
        $today = $now->toDateString();
        $punches = DB::table('hr_attendance_punches')->where('employee_id', $e->id)
            ->where('at', '>=', $now->startOfDay()->utc()->toDateTimeString() . '+00')->orderBy('at')
            ->get(['at', 'accepted', 'direction', 'reason', 'distance_m']);
        $accepted = 0;
        $list = [];
        foreach ($punches as $p) {
            $kind = $p->accepted ? ($accepted % 2 === 0 ? 'in' : 'out') : 'refused';
            if ($p->accepted) {
                $accepted++;
            }
            $list[] = ['time' => CarbonImmutable::parse((string) $p->at)->setTimezone($tz)->format('H:i'), 'kind' => $kind, 'note' => $p->accepted ? null : $p->reason];
        }
        $in = $accepted % 2 === 1;
        $since = null;
        if ($in) {
            $lastIn = array_values(array_filter($list, fn ($x) => $x['kind'] === 'in'));
            $since = end($lastIn)['time'] ?? null;
        }
        $shift = $this->calendar->shiftFor((int) $e->id, $today);

        return [
            'employee' => ['name' => $e->name, 'first_name' => $e->first_name, 'code' => $e->code],
            'checked_in' => $in,
            'since' => $since,
            'today' => $list,
            'date' => $now->format('l, d M Y'),
            'shift' => $shift ? ['name' => $shift->name, 'start' => substr((string) $shift->start_time, 0, 5), 'end' => substr((string) $shift->end_time, 0, 5)] : null,
            'location' => (string) HrSettings::get('attendance.web_location'),
        ];
    }

    private static function deviceName(string $ua): string
    {
        if (preg_match('/Android [\d.]+; ([^;)]+?)(?: Build|\))/', $ua, $m)) {
            return trim($m[1]) === 'K' ? 'Android phone' : 'Android – ' . trim($m[1]);
        }

        return match (true) {
            str_contains($ua, 'iPhone') => 'iPhone',
            str_contains($ua, 'Android') => 'Android phone',
            default => 'Browser',
        };
    }
}
