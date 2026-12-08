<?php

declare(strict_types=1);

namespace Modules\Production\Http\Controllers;

use App\Core\Support\AsterStatus;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Production\Http\Middleware\LogAsterApi;
use Modules\Production\Services\AsterWorkOrders;

/** Production → Aster Data: what the ERP gives Aster Data now, what it does not give and why, and the log of API calls. */
final class AsterLogController extends Controller
{
    public function index(Request $request, AsterWorkOrders $aster): Response
    {
        $f = $request->validate([
            'ping' => ['nullable', 'boolean'],
            'errors' => ['nullable', 'boolean'],
            'wo' => ['nullable', 'string', 'max:40'],
            'limit' => ['nullable', 'integer', 'min:50', 'max:2000'],
        ]);
        $limit = (int) ($f['limit'] ?? 200);
        $q = DB::table('prd_aster_log')->orderByDesc('id');
        if (! ($f['ping'] ?? false)) {
            $q->where('path', 'not like', '%/ping');
        }
        if ($f['errors'] ?? false) {
            $q->where(fn ($w) => $w->where('status', '>=', 400)->orWhereNotNull('error'));
        }
        if (trim((string) ($f['wo'] ?? '')) !== '') {
            $q->whereRaw('EXISTS (SELECT 1 FROM unnest(work_orders) n WHERE upper(n) LIKE ?)', ['%' . strtoupper(trim($f['wo'])) . '%']);
        }
        $active = $aster->active();

        return Inertia::render('production/AsterLog', [
            'rows' => $q->limit($limit)->get(['id', 'created_at', 'method', 'path', 'query', 'status', 'duration_ms', 'ip', 'token_name', 'summary', 'work_orders', 'error'])
                ->map(function ($r) {
                    $r->work_orders = $r->work_orders ? str_getcsv(trim((string) $r->work_orders, '{}')) : [];

                    return $r;
                }),
            'limit' => $limit,
            'filters' => ['ping' => (bool) ($f['ping'] ?? false), 'errors' => (bool) ($f['errors'] ?? false), 'wo' => (string) ($f['wo'] ?? '')],
            'status' => AsterStatus::get(),
            'lastActive' => DB::table('prd_aster_log')->where('path', 'like', '%/work-orders/active')->orderByDesc('id')->first(['created_at', 'status', 'summary']),
            'calls24h' => DB::table('prd_aster_log')->where('created_at', '>', now()->subDay())->count(),
            'active' => $active,
            'notSent' => $aster->notSent($active),
            'keepDays' => LogAsterApi::KEEP_DAYS,
            'woUuids' => DB::table('prd_work_orders')->whereIn('number', collect($active)->flatMap(fn ($e) => [$e['number'], ...array_column($e['sub_assemblies'], 'number')])->all())
                ->pluck('uuid', 'number'),
        ]);
    }
}
