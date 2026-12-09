<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** A user whose password must be changed (too weak for the current rules, or set by the admin) can only open the password page. */
class RequirePasswordChange
{
    private const ALLOWED = ['password.edit', 'password.update', 'logout', 'aster-status', 'hr.attend'];

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if ($user === null || ! $user->must_change_password || in_array($request->route()?->getName(), self::ALLOWED, true)) {
            return $next($request);
        }
        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json(['message' => 'Change your password first (Settings → Password).'], 403);
        }

        return redirect()->route('password.edit')->with('error', 'Your password no longer meets the company rules – change it now.');
    }
}
