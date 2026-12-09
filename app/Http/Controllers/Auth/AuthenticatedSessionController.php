<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Core\Security\PasswordPolicy;
use App\Core\Security\SecuritySettings;
use App\Core\Security\TwoFactor;
use App\Http\Requests\Auth\LoginRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;
use Inertia\Response;

class AuthenticatedSessionController extends Controller
{
    /**
     * Show the login page.
     */
    public function create(Request $request): Response
    {
        return Inertia::render('auth/Login', [
            'canResetPassword' => Route::has('password.request'),
            'status' => $request->session()->get('status'),
        ]);
    }

    /**
     * Handle an incoming authentication request.
     */
    public function store(LoginRequest $request): RedirectResponse
    {
        $request->authenticate();
        $user = Auth::user();

        // the password no longer meets the rules: must be changed right after login
        if (SecuritySettings::get('weak_password_change') && PasswordPolicy::problems((string) $request->input('password')) !== [] && ! $user->must_change_password) {
            DB::table('users')->where('id', $user->id)->update(['must_change_password' => true]);
        }

        // two-step login: log out again until the e-mailed code is entered (not in a browser that passed it recently)
        if (TwoFactor::required($user) && ! TwoFactor::trusted($request, (int) $user->id)) {
            $remember = $request->boolean('remember');
            Auth::guard('web')->logout();
            $request->session()->regenerate();
            $sent = TwoFactor::send($user, $request);
            $request->session()->put('login.2fa', ['user' => (int) $user->id, 'remember' => $remember, 'at' => time(), 'to' => $sent['to'], 'sent_at' => time()]);

            return to_route('two-factor.show')->with($sent['ok'] ? 'status' : 'error', $sent['ok'] ? null : $sent['message']);
        }

        $request->session()->regenerate();

        return redirect()->intended(route('dashboard', absolute: false));
    }

    /**
     * Destroy an authenticated session.
     */
    public function destroy(Request $request): RedirectResponse
    {
        Auth::guard('web')->logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect('/');
    }
}
