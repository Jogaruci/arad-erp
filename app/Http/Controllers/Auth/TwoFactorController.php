<?php

namespace App\Http\Controllers\Auth;

use App\Core\Security\TwoFactor;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** Second step of the login: the code sent by e-mail. */
class TwoFactorController extends Controller
{
    private const PENDING_MINUTES = 15;

    public function show(Request $request): Response|RedirectResponse
    {
        $p = $this->pending($request);
        if ($p === null) {
            return to_route('login');
        }

        return Inertia::render('auth/TwoFactor', [
            'to' => $p['to'] ?? '',
            'canResendIn' => max(0, 60 - (time() - (int) ($p['sent_at'] ?? 0))),
            'error' => $request->session()->get('error'),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $p = $this->pending($request);
        if ($p === null) {
            return to_route('login')->with('status', 'The login took too long – sign in again.');
        }
        $request->validate(['code' => ['required', 'string', 'max:20'], 'trust' => ['boolean']]);
        $key = 'login-code|' . $p['user'] . '|' . $request->ip();
        if (RateLimiter::tooManyAttempts($key, 10)) {
            throw ValidationException::withMessages(['code' => 'Too many attempts. Wait ' . RateLimiter::availableIn($key) . ' s.']);
        }
        $error = TwoFactor::verify((int) $p['user'], (string) $request->input('code'));
        if ($error !== null) {
            RateLimiter::hit($key, 600);
            throw ValidationException::withMessages(['code' => $error]);
        }
        RateLimiter::clear($key);
        $user = DB::table('users')->where('id', $p['user'])->whereNull('deleted_at')->where('is_active', true)->first();
        if ($user === null) {
            $request->session()->forget('login.2fa');

            return to_route('login');
        }
        $request->session()->forget('login.2fa');
        Auth::loginUsingId((int) $user->id, (bool) $p['remember']);
        $request->session()->regenerate();
        if ($request->boolean('trust')) {
            TwoFactor::trust($request, (int) $user->id);
        }

        return redirect()->intended(route('dashboard', absolute: false));
    }

    public function resend(Request $request): RedirectResponse
    {
        $p = $this->pending($request);
        if ($p === null) {
            return to_route('login');
        }
        if (time() - (int) ($p['sent_at'] ?? 0) < 60) {
            return back()->with('error', 'Wait a minute before sending a new code.');
        }
        $user = DB::table('users')->where('id', $p['user'])->first();
        $sent = TwoFactor::send($user, $request);
        $request->session()->put('login.2fa', ['sent_at' => time(), 'to' => $sent['to']] + $p);

        return back()->with($sent['ok'] ? 'status' : 'error', $sent['ok'] ? 'A new code was sent.' : $sent['message']);
    }

    public function cancel(Request $request): RedirectResponse
    {
        $request->session()->forget('login.2fa');

        return to_route('login');
    }

    /** @return array<string, mixed>|null */
    private function pending(Request $request): ?array
    {
        $p = $request->session()->get('login.2fa');
        if (! is_array($p) || time() - (int) ($p['at'] ?? 0) > self::PENDING_MINUTES * 60) {
            $request->session()->forget('login.2fa');

            return null;
        }

        return $p;
    }
}
