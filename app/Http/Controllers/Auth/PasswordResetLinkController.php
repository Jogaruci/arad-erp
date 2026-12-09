<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use App\Core\Security\AccountEmails;
use App\Models\User;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;
use Inertia\Inertia;
use Inertia\Response;

class PasswordResetLinkController extends Controller
{
    /**
     * Show the password reset link request page.
     */
    public function create(Request $request): Response
    {
        return Inertia::render('auth/ForgotPassword', [
            'status' => $request->session()->get('status'),
        ]);
    }

    /**
     * Handle an incoming password reset link request.
     *
     * @throws \Illuminate\Validation\ValidationException
     */
    public function store(Request $request): RedirectResponse
    {
        $request->validate([
            'email' => 'required|string|max:255',      // e-mail, backup e-mail, username or employee code
        ]);
        $message = __('If the account exists, a reset link was sent to its e-mail addresses.');
        $key = 'pw-reset|' . mb_strtolower(trim((string) $request->input('email'))) . '|' . $request->ip();
        if (RateLimiter::tooManyAttempts($key, 3)) {
            return back()->with('status', $message);
        }
        RateLimiter::hit($key, 300);

        $row = AccountEmails::findUser((string) $request->input('email'));
        $to = $row ? AccountEmails::for($row) : [];
        if ($row !== null && $to !== []) {
            $user = User::query()->find($row->id);
            $token = Password::broker()->createToken($user);
            $url = url(route('password.reset', ['token' => $token, 'email' => $user->email], false));
            $minutes = (int) config('auth.passwords.' . config('auth.defaults.passwords') . '.expire', 60);
            $app = (string) config('app.name');
            $body = "Hello {$user->name},\n\nsomeone (hopefully you) asked to reset the password of your {$app} account.\n\n"
                . "Set a new password here (the link works for {$minutes} minutes):\n{$url}\n\n"
                . "If you did not ask for it, ignore this e-mail – your password stays the same.\n";
            try {
                Mail::raw($body, function ($m) use ($to, $app): void {
                    $m->to($to)->subject("Reset your {$app} password");
                });
            } catch (Throwable $e) {
                report($e);
            }
        }

        return back()->with('status', $message);
    }
}
