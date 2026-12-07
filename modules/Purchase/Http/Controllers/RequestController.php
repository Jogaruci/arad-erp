<?php

declare(strict_types=1);

namespace Modules\Purchase\Http\Controllers;

use App\Core\Http\Concerns\HandlesDatabaseWrites;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Purchase\Services\Demand;
use Modules\Purchase\Support\Num;

/** Purchase requests: "we need N of this" (production, office, tools, ...). */
final class RequestController extends Controller
{
    use HandlesDatabaseWrites;

    public function index(Request $request): Response
    {
        $f = $request->validate([
            'status' => ['nullable', Rule::in(['open', 'waiting', 'added', 'closed', 'cancelled', 'all'])],
            'q' => ['nullable', 'string', 'max:100'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
        ]);
        $status = $f['status'] ?? 'open';
        $user = $request->user();
        abort_unless($user->can('purchase.list.view') || $user->can('purchase.request.create'), 403);
        // who only makes requests sees their own
        $onlyOwn = ! $user->can('purchase.list.view') && ! $user->can('purchase.request.approve');

        $query = DB::table('pur_requests as r')
            ->join('inv_items as i', 'i.id', '=', 'r.item_id')
            ->leftJoin('users as u', 'u.id', '=', 'r.requested_by')
            ->leftJoin('users as cu', 'cu.id', '=', 'r.closed_by')
            ->leftJoin('users as au', 'au.id', '=', 'r.approved_by')
            ->leftJoin('files as fl', 'fl.id', '=', 'i.image_file_id')
            ->where('r.source', 'manual')
            ->when($onlyOwn, fn ($q) => $q->where('r.requested_by', $user->id));
        match ($status) {
            'all' => null,
            'waiting' => $query->where('r.status', 'open')->whereNull('r.approved_at'),
            'added' => $query->where('r.status', 'open')->whereNotNull('r.approved_at'),
            default => $query->where('r.status', $status),
        };
        if (! empty($f['q'])) {
            $like = '%' . addcslashes(mb_strtolower($f['q']), '%_\\') . '%';
            $query->where(fn ($w) => $w->whereRaw('lower(r.number) LIKE ?', [$like])->orWhereRaw('lower(i.name) LIKE ?', [$like])
                ->orWhereRaw('lower(i.code) LIKE ?', [$like])->orWhereRaw('lower(COALESCE(i.part_number, \'\')) LIKE ?', [$like])
                ->orWhereRaw('lower(COALESCE(r.note, \'\')) LIKE ?', [$like]));
        }
        if (! empty($f['from'])) {
            $query->whereDate('r.created_at', '>=', $f['from']);
        }
        if (! empty($f['to'])) {
            $query->whereDate('r.created_at', '<=', $f['to']);
        }

        return Inertia::render('purchase/Requests', [
            'filters' => ['status' => $status, 'q' => $f['q'] ?? '', 'from' => $f['from'] ?? '', 'to' => $f['to'] ?? ''],
            'rows' => $query->orderByDesc('r.id')->limit(500)->get([
                'r.uuid', 'r.number', 'r.quantity', 'r.needed_by', 'r.note', 'r.status', 'r.source', 'r.source_ref', 'r.created_at', 'r.closed_at',
                'r.requested_by as requested_by_id', 'u.name as requested_by', 'cu.name as closed_by',
                'i.uuid as item_uuid', 'i.code', 'i.name', 'i.part_number', 'i.unit_code', 'r.approved_at', 'au.name as approved_by',
                DB::raw(Demand::thumbSql() . ' AS image_uuid'),
            ])->map(function ($r) {
                $r->quantity = Num::plain($r->quantity);
                $r->thumb = Demand::thumb($r->image_uuid);
                unset($r->image_uuid);

                return $r;
            }),
        ]);
    }

    /** Item picker (code, name, part number, values). */
    public function lookup(Request $request): JsonResponse
    {
        $words = preg_split('/\s+/u', trim((string) $request->query('q', '')), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if ($words === []) {
            return response()->json(['rows' => []]);
        }

        return response()->json(['rows' => DB::table('inv_items as i')
            ->whereNull('i.deleted_at')
            ->whereIn('i.id', function ($sub) use ($words): void {
                $sub->select('item_id')->from('inv_item_search');
                foreach (array_slice($words, 0, 6) as $word) {
                    $sub->whereRaw('search_text LIKE erp_search_normalize(?)', ['%' . addcslashes(mb_strtolower($word), '%_\\') . '%']);
                }
            })
            ->orderByRaw("i.status = 'active' DESC")->orderBy('i.code_number')->limit(20)
            ->get(['i.uuid', 'i.code', 'i.name', 'i.part_number', 'i.unit_code', 'i.status'])]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'item_uuid' => ['required', 'uuid'],
            'quantity' => ['required', 'numeric', 'gt:0', 'max:99999999'],
            'needed_by' => ['nullable', 'date'],
            'note' => ['nullable', 'string', 'max:500'],
            'add_to_deficit' => ['nullable', 'boolean'],
        ]);
        // an approver may approve own requests at once
        $approve = ($data['add_to_deficit'] ?? false) && $request->user()->can('purchase.request.approve');
        $itemId = DB::table('inv_items')->where('uuid', $data['item_uuid'])->whereNull('deleted_at')->value('id');
        abort_if($itemId === null, 404);

        $number = $this->guardWrite(fn () => DB::table('pur_requests')->insertGetId([
            'item_id' => $itemId,
            'quantity' => $data['quantity'],
            'needed_by' => $data['needed_by'] ?? null,
            'note' => $data['note'] ?? null,
            'requested_by' => $request->user()->id,
            'approved_by' => $approve ? $request->user()->id : null,
            'approved_at' => $approve ? now() : null,
        ]));

        $no = DB::table('pur_requests')->where('id', $number)->value('number');

        return back()->with('success', $approve ? "Request {$no} approved – it is in the Production Deficit." : "Request {$no} saved – waiting for approval (head of purchase / production).");
    }

    /** Approval (head of purchase / production, admin): the request goes to the Production Deficit (or out again). */
    public function approve(Request $request, string $uuid): RedirectResponse
    {
        $data = $request->validate(['on' => ['required', 'boolean']]);
        $row = DB::table('pur_requests')->where('uuid', $uuid)->where('status', 'open')->first(['id', 'number', 'version']);
        abort_if($row === null, 404);
        $this->guardWrite(fn () => $this->updateVersioned('pur_requests', (int) $row->id, (int) $row->version, [
            'approved_at' => $data['on'] ? now() : null,
            'approved_by' => $data['on'] ? $request->user()->id : null,
            'updated_at' => now(),
        ]));

        return back()->with('success', $data['on'] ? "{$row->number} approved – added to the Production Deficit." : "{$row->number} approval withdrawn – taken out of the Production Deficit.");
    }

    /** close = done (bought / no longer needed), cancel = entered by mistake */
    public function status(Request $request, string $uuid): RedirectResponse
    {
        $data = $request->validate(['status' => ['required', Rule::in(['closed', 'cancelled', 'open'])]]);
        $row = DB::table('pur_requests')->where('uuid', $uuid)->first(['id', 'requested_by', 'version']);
        abort_if($row === null, 404);
        abort_unless((int) $row->requested_by === (int) $request->user()->id || $request->user()->can('purchase.request.manage'), 403);

        $this->guardWrite(fn () => $this->updateVersioned('pur_requests', (int) $row->id, (int) $row->version, [
            'status' => $data['status'],
            'closed_by' => $data['status'] === 'open' ? null : $request->user()->id,
            'closed_at' => $data['status'] === 'open' ? null : now(),
            'updated_at' => now(),
        ]));

        return back()->with('success', 'Request updated.');
    }
}
