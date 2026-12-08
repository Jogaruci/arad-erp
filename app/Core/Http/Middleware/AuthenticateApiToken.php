<?php

declare(strict_types=1);

namespace App\Core\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * API access for other systems (Aster Data, later the distributor portal):
 *   Authorization: Bearer <token>
 * The token must have the ability given as middleware parameter, e.g. api.token:serials.write.
 * Requests run as the token's user, so the audit log shows who changed what.
 */
final class AuthenticateApiToken
{
    public function handle(Request $request, Closure $next, string $ability = ''): Response
    {
        $request->headers->set('Accept', 'application/json');   // errors as JSON
        $plain = (string) $request->bearerToken();
        if ($plain === '') {
            return response()->json(['message' => 'Missing API token (Authorization: Bearer ...).'], 401);
        }
        $token = DB::table('api_tokens')->where('token_hash', hash('sha256', $plain))->whereNull('revoked_at')->first();
        if ($token === null) {
            return response()->json(['message' => 'Invalid or revoked API token.'], 401);
        }
        $abilities = trim((string) $token->abilities, '{}') === '' ? [] : explode(',', trim((string) $token->abilities, '{}'));
        if ($ability !== '' && ! in_array($ability, $abilities, true)) {
            return response()->json(['message' => "This token may not do: {$ability}."], 403);
        }
        $user = \App\Models\User::query()->find($token->user_id);
        if ($user === null || ! ($user->is_active ?? true)) {
            return response()->json(['message' => 'The user of this token is inactive.'], 403);
        }
        Auth::setUser($user);
        DB::select("SELECT set_config('erp.user_id', ?, false), set_config('erp.ip', ?, false)", [(string) $user->id, (string) $request->ip()]);
        // at most once a minute (enough for the "connected" dot, which allows 3 minutes)
        if ($token->last_used_at === null || strtotime((string) $token->last_used_at) < time() - 50) {
            DB::table('api_tokens')->where('id', $token->id)->update(['last_used_at' => now(), 'last_used_ip' => $request->ip()]);
        }
        $request->attributes->set('api_token', $token);

        return $next($request);
    }
}
