<?php

declare(strict_types=1);

namespace App\Core\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Safety net: the system is reachable from the internet and accounts are
 * created only by administrators, so the starter kit's /register is closed
 * even if registration is accidentally re-enabled in config/fortify.php.
 */
final class BlockPublicRegistration
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! config('erp.allow_registration') && $request->is('register', 'register/*')) {
            abort(404);
        }

        return $next($request);
    }
}
