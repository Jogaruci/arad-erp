<?php

declare(strict_types=1);

namespace App\Core\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * Tells PostgreSQL who is making the request, so database triggers can
 * write the user id and IP address into audit_log and stock movements.
 * Also logs out users that were deactivated while logged in.
 */
final class SetDatabaseActor
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = Auth::user();

        if ($user !== null && (! ($user->is_active ?? true) || $user->deleted_at !== null)) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect()->route('login')->withErrors(['email' => 'Your account is inactive.']);
        }

        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::select(
                "SELECT set_config('erp.user_id', ?, false), set_config('erp.ip', ?, false)",
                [$user ? (string) $user->getAuthIdentifier() : '', (string) $request->ip()]
            );
        }

        return $next($request);
    }
}
