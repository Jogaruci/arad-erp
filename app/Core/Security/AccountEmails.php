<?php

declare(strict_types=1);

namespace App\Core\Security;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Throwable;

/**
 * Where the password reset link and the login code of an account go: the login e-mail (unless it is a made-up one),
 * the backup e-mail of the account, and e-mails other modules add (HR: the employee's work / personal e-mail when ticked).
 * When none of them exists, the employee's personal (else work) e-mail from HR is used anyway.
 */
final class AccountEmails
{
    /** @return list<string> */
    public static function for(object $user): array
    {
        $list = [(string) $user->email, (string) ($user->backup_email ?? '')];
        if (app()->bound('erp.recovery.emails')) {
            $list = array_merge($list, (array) app('erp.recovery.emails')((int) $user->id));
        }
        $out = self::clean($list);
        // no usable address at all (e.g. the company e-mail is not made yet): the e-mails other modules know (HR: personal, then work e-mail)
        if ($out === [] && app()->bound('erp.recovery.fallback')) {
            $out = self::clean((array) app('erp.recovery.fallback')((int) $user->id));
        }

        return $out;
    }

    /** @param list<string> $list @return list<string> */
    private static function clean(array $list): array
    {
        $out = [];
        foreach ($list as $e) {
            $e = mb_strtolower(trim((string) $e));
            if ($e !== '' && filter_var($e, FILTER_VALIDATE_EMAIL) && ! str_ends_with($e, '.invalid') && ! in_array($e, $out, true)) {
                $out[] = $e;
            }
        }

        return $out;
    }

    /** "r***@gmail.com, a***@atreyo.in" – shown on the code page without revealing the full address. @param list<string> $emails */
    public static function masked(array $emails): string
    {
        return implode(', ', array_map(function (string $e) {
            [$name, $domain] = explode('@', $e, 2) + [1 => ''];

            return mb_substr($name, 0, 1) . str_repeat('*', max(2, min(6, mb_strlen($name) - 1))) . '@' . $domain;
        }, $emails));
    }

    /** Find an account by e-mail, backup e-mail or a login another module resolves (HR: username / employee code). */
    public static function findUser(string $login): ?object
    {
        $login = trim($login);
        if ($login === '') {
            return null;
        }
        if (! str_contains($login, '@') && app()->bound('erp.login.resolver')) {
            $login = (string) (app('erp.login.resolver')($login) ?? $login);
        }
        $q = DB::table('users')->whereNull('deleted_at')->where('is_active', true);

        $row = (clone $q)->whereRaw('lower(email) = lower(?)', [$login])->first()
            ?? (clone $q)->whereRaw('lower(backup_email) = lower(?)', [$login])->first();
        if ($row === null && str_contains($login, '@') && app()->bound('erp.recovery.lookup')) {
            $id = app('erp.recovery.lookup')($login);          // HR: the personal / work e-mail of an employee
            $row = $id ? (clone $q)->where('id', $id)->first() : null;
        }

        return $row;
    }

    /**
     * Sends the password reset link to every e-mail of the account.
     * @return array{to: list<string>, error: ?string}
     */
    public static function sendResetLink(object $row): array
    {
        $to = self::for($row);
        if ($to === []) {
            return ['to' => [], 'error' => 'The account has no e-mail address for the reset link.'];
        }
        $user = User::query()->find($row->id);
        $token = Password::broker()->createToken($user);
        $url = url(route('password.reset', ['token' => $token, 'email' => $user->email], false));
        $minutes = (int) config('auth.passwords.' . config('auth.defaults.passwords') . '.expire', 60);
        $app = (string) config('app.name');
        $body = "Hello {$user->name},\n\na new password was requested for your {$app} account.\n\n"
            . "Set a new password here (the link works for {$minutes} minutes):\n{$url}\n\n"
            . "If you did not ask for it, ignore this e-mail – your password stays the same.\n";
        try {
            Mail::raw($body, function ($m) use ($to, $app): void {
                $m->to($to)->subject("Reset your {$app} password");
            });
        } catch (Throwable $e) {
            report($e);

            return ['to' => $to, 'error' => 'The e-mail could not be sent: ' . mb_substr($e->getMessage(), 0, 200)];
        }

        return ['to' => $to, 'error' => null];
    }
}
