<?php

declare(strict_types=1);

namespace App\Core\Http\Controllers;

use App\Core\Security\SecuritySettings;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/** Administration → Security: password rules, session length, two-step login (roles here, single users on the user page). */
final class SecurityController extends Controller
{
    public function edit(): Response
    {
        $twoFactorUsers = DB::table('users')->whereNull('deleted_at')->where('two_factor', '<>', 'default')->orderBy('name')->get(['id', 'name', 'email', 'two_factor']);

        return Inertia::render('core/Security', [
            'settings' => SecuritySettings::all(),
            'roles' => DB::table('roles as r')->orderBy('r.name')->get(['r.id', 'r.name', 'r.code', 'r.two_factor',
                DB::raw('(SELECT count(*) FROM user_role ur JOIN users u ON u.id = ur.user_id WHERE ur.role_id = r.id AND u.deleted_at IS NULL AND u.is_active) AS users')]),
            'users' => $twoFactorUsers,
            'mustChange' => DB::table('users')->whereNull('deleted_at')->where('must_change_password', true)->count(),
            'mailOn' => ! in_array(config('mail.default'), ['log', 'array'], true),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $d = $request->validate([
            'password_min' => ['required', 'integer', 'between:6,64'],
            'password_mixed' => ['boolean'],
            'password_numbers' => ['boolean'],
            'password_symbols' => ['boolean'],
            'weak_password_change' => ['boolean'],
            'session_minutes' => ['required', 'integer', 'between:5,10080'],
            'code_minutes' => ['required', 'integer', 'between:2,60'],
            'remember_days' => ['required', 'integer', 'between:0,365'],
        ]);
        SecuritySettings::put([
            'password_min' => (int) $d['password_min'], 'password_mixed' => (bool) ($d['password_mixed'] ?? false),
            'password_numbers' => (bool) ($d['password_numbers'] ?? false), 'password_symbols' => (bool) ($d['password_symbols'] ?? false),
            'weak_password_change' => (bool) ($d['weak_password_change'] ?? false), 'session_minutes' => (int) $d['session_minutes'],
            'code_minutes' => (int) $d['code_minutes'], 'remember_days' => (int) $d['remember_days'],
        ], (int) $request->user()->id);

        return back()->with('success', 'Security settings saved.');
    }

    /** Two-step login for everyone with the role. */
    public function role(Request $request, int $role): RedirectResponse
    {
        $d = $request->validate(['two_factor' => ['required', 'boolean']]);
        DB::table('roles')->where('id', $role)->update(['two_factor' => (bool) $d['two_factor']]);

        return back()->with('success', $d['two_factor'] ? 'Two-step login switched on for the role.' : 'Two-step login switched off for the role.');
    }

    /** Forget the trusted browsers of a user (the code is asked again at the next login). */
    public function forgetDevices(int $user): RedirectResponse
    {
        DB::table('user_trusted_devices')->where('user_id', $user)->delete();

        return back()->with('success', 'Trusted browsers forgotten – the code will be asked at the next login.');
    }
}
