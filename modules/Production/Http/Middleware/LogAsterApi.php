<?php

declare(strict_types=1);

namespace Modules\Production\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Writes every call of the Aster Data API (/api/v1/...) to prd_aster_log, including refused ones
 * (wrong token etc.), so the head of production sees in Production → Aster Data log what was asked and answered.
 * Placed before the token check. Logging never breaks the API.
 */
final class LogAsterApi
{
    public const KEEP_DAYS = 60;

    public function handle(Request $request, Closure $next): Response
    {
        $start = microtime(true);
        $response = $next($request);
        try {
            $this->write($request, $response, (int) round((microtime(true) - $start) * 1000));
        } catch (Throwable $e) {
            report($e);
        }

        return $response;
    }

    private function write(Request $request, Response $response, int $ms): void
    {
        $path = '/' . ltrim($request->path(), '/');
        $body = $response instanceof JsonResponse ? $response->getData(true) : json_decode((string) $response->getContent(), true);
        $body = is_array($body) ? $body : [];
        $status = $response->getStatusCode();
        $token = $request->attributes->get('api_token');

        $summary = null;
        $wos = [];
        $error = null;
        if (isset($body['work_orders']) && is_array($body['work_orders'])) {        // work-orders/active
            foreach ($body['work_orders'] as $wo) {
                $wos[] = (string) ($wo['number'] ?? '');
                foreach ((array) ($wo['sub_assemblies'] ?? []) as $sub) {
                    $wos[] = (string) ($sub['number'] ?? '');
                }
            }
            $summary = count($body['work_orders']) === 0 ? 'no work orders to send' : count($body['work_orders']) . ' WO sent' . (count($wos) > count($body['work_orders']) ? ' (with sub-assemblies)' : '');
        } elseif (array_key_exists('added', $body)) {                                 // POST serials
            $wos[] = (string) ($body['work_order'] ?? $request->input('work_order', ''));
            $summary = sprintf('%d serials received: added %d, updated %d, refused %d',
                count((array) $request->input('serials', [])), (int) $body['added'], (int) ($body['updated'] ?? 0), count((array) ($body['errors'] ?? [])));
            if (! empty($body['errors'])) {
                $error = implode('; ', array_slice(array_map(fn ($e) => ($e['serial'] ?? '') . ': ' . ($e['error'] ?? ''), (array) $body['errors']), 0, 10));
            }
        } elseif (isset($body['number']) && str_ends_with($path, '/work-orders')) {  // check one WO
            $wos[] = (string) $body['number'];
            $summary = 'WO checked, status ' . ($body['status'] ?? '?');
        } elseif (isset($body['status']) && $body['status'] === 'ok') {
            $summary = 'ping';
        }
        if ($status >= 400) {
            $error = trim(($error ? $error . '; ' : '') . (string) ($body['message'] ?? $response->getStatusCode()));
            if ($request->isMethod('post') && $request->input('work_order')) {
                $wos[] = (string) $request->input('work_order');
            }
        }

        $wos = array_values(array_unique(array_filter($wos)));
        DB::table('prd_aster_log')->insert([
            'method' => $request->method(),
            'path' => mb_substr($path, 0, 200),
            'query' => $request->getQueryString() ? mb_substr((string) $request->getQueryString(), 0, 300) : null,
            'status' => $status,
            'duration_ms' => $ms,
            'ip' => $request->ip(),
            'token_id' => $token->id ?? null,
            'token_name' => $token->name ?? null,
            'summary' => $summary,
            'work_orders' => $wos ? '{' . implode(',', array_map(fn ($n) => '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $n) . '"', $wos)) . '}' : null,
            'error' => $error !== null ? mb_substr($error, 0, 2000) : null,
        ]);
        if (random_int(1, 500) === 1) {
            DB::table('prd_aster_log')->where('created_at', '<', now()->subDays(self::KEEP_DAYS))->delete();
        }
    }
}
