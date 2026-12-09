<?php

declare(strict_types=1);

namespace App\Core\Security;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Throwable;

/**
 * Two-step login with a code sent by e-mail. Required for a user when the user is set to "on",
 * or (user set to "default") when any of the user's roles has two-step login switched on.
 */
final class TwoFactor
{
    public const COOKIE = 'erp_trusted_browser';
    private const MAX_ATTEMPTS = 5;

    public static function required(object $user): bool
    {
        $mode = (string) ($user->two_factor ?? 'default');
        if ($mode !== 'default') {
            return $mode === 'on';
        }

        return DB::table('user_role as ur')->join('roles as r', 'r.id', '=', 'ur.role_id')
            ->where('ur.user_id', $user->id)->where('r.two_factor', true)->exists();
    }

    /** The browser already passed the code (cookie still valid). */
    public static function trusted(Request $request, int $userId): bool
    {
        $plain = (string) $request->cookie(self::COOKIE, '');
        if ($plain === '') {
            return false;
        }
        $row = DB::table('user_trusted_devices')->where('token_hash', hash('sha256', $plain))->where('user_id', $userId)->where('expires_at', '>', now())->first();
        if ($row === null) {
            return false;
        }
        DB::table('user_trusted_devices')->where('id', $row->id)->update(['last_used_at' => now(), 'ip' => $request->ip()]);

        return true;
    }

    public static function trust(Request $request, int $userId): void
    {
        $days = (int) SecuritySettings::get('remember_days');
        if ($days <= 0) {
            return;
        }
        $plain = Str::random(64);
        DB::table('user_trusted_devices')->insert([
            'user_id' => $userId, 'token_hash' => hash('sha256', $plain), 'expires_at' => now()->addDays($days),
            'user_agent' => mb_substr((string) $request->userAgent(), 0, 250), 'ip' => $request->ip(), 'last_used_at' => now(),
        ]);
        DB::table('user_trusted_devices')->where('expires_at', '<', now())->delete();
        Cookie::queue(Cookie::make(self::COOKIE, $plain, $days * 24 * 60, null, null, null, true, false, 'lax'));
    }

    /** Sends a new code. @return array{ok: bool, to: string, message: ?string} */
    public static function send(object $user, Request $request): array
    {
        $to = AccountEmails::for($user);
        if ($to === []) {
            return ['ok' => false, 'to' => '', 'message' => 'Your account has no e-mail address for the login code. Ask the administrator to add a backup e-mail.'];
        }
        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $minutes = max(2, (int) SecuritySettings::get('code_minutes'));
        DB::table('user_login_codes')->where('user_id', $user->id)->whereNull('used_at')->update(['used_at' => now()]);
        DB::table('user_login_codes')->insert(['user_id' => $user->id, 'code_hash' => hash('sha256', $code), 'expires_at' => now()->addMinutes($minutes), 'ip' => $request->ip()]);
        DB::table('user_login_codes')->where('created_at', '<', now()->subDays(7))->delete();
        $app = (string) config('app.name');
        $body = "Hello {$user->name},\n\nyour login code for {$app}:\n\n    {$code}\n\nIt is valid for {$minutes} minutes. "
            . "Login attempt from IP {$request->ip()} at " . now()->format('d.m.Y H:i') . ".\n\nIf it was not you, change your password and tell the administrator.\n";
        try {
            Mail::raw($body, function ($m) use ($to, $code, $app): void {
                $m->to($to)->subject("{$code} – login code for {$app}");
            });
        } catch (Throwable $e) {
            report($e);

            return ['ok' => false, 'to' => AccountEmails::masked($to), 'message' => 'The e-mail with the code could not be sent. Ask the administrator to check the system e-mail.'];
        }

        return ['ok' => true, 'to' => AccountEmails::masked($to), 'message' => null];
    }

    /** null = correct; otherwise the error text. */
    public static function verify(int $userId, string $code): ?string
    {
        $row = DB::table('user_login_codes')->where('user_id', $userId)->whereNull('used_at')->orderByDesc('id')->first();
        if ($row === null || strtotime((string) $row->expires_at) < time()) {
            return 'The code has expired. Send a new one.';
        }
        if ($row->attempts >= self::MAX_ATTEMPTS) {
            return 'Too many wrong codes. Send a new one.';
        }
        if (! hash_equals((string) $row->code_hash, hash('sha256', preg_replace('/\D/', '', $code) ?? ''))) {
            DB::table('user_login_codes')->where('id', $row->id)->increment('attempts');

            return 'Wrong code.';
        }
        DB::table('user_login_codes')->where('id', $row->id)->update(['used_at' => now()]);

        return null;
    }
}
