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
            'status' => ['nullable', Rule::in(['open', 'waiting', 'added', 'custom', 'closed', 'cancelled', 'all'])],
            'q' => ['nullable', 'string', 'max:100'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
        ]);
        $status = $f['status'] ?? 'open';
        $user = $request->user();
        abort_unless($user->can('purchase.list.view') || $user->can('purchase.request.create') || $user->can('purchase.request.custom'), 403);
        // who only makes requests sees their own
        $onlyOwn = ! $user->can('purchase.list.view') && ! $user->can('purchase.request.approve');

        $query = DB::table('pur_requests as r')
            ->leftJoin('inv_items as i', 'i.id', '=', 'r.item_id')      // custom requests: no item, the lines are on their RFQ
            ->leftJoin('pur_rfqs as q', 'q.id', '=', 'r.rfq_id')
            ->leftJoin('inv_suppliers as s', 's.id', '=', 'q.supplier_id')
            ->leftJoin('users as u', 'u.id', '=', 'r.requested_by')
            ->leftJoin('users as cu', 'cu.id', '=', 'r.closed_by')
            ->leftJoin('users as au', 'au.id', '=', 'r.approved_by')
            ->leftJoin('files as fl', 'fl.id', '=', 'i.image_file_id')
            ->where('r.source', 'manual')
            ->when($onlyOwn, fn ($q) => $q->where('r.requested_by', $user->id));
        match ($status) {
            'all' => null,
            'waiting' => $query->where('r.status', 'open')->whereNull('r.approved_at')->whereNull('r.custom_kind'),
            'added' => $query->where('r.status', 'open')->whereNotNull('r.approved_at'),
            'custom' => $query->where('r.status', 'open')->whereNotNull('r.custom_kind'),
            default => $query->where('r.status', $status),
        };
        if (! empty($f['q'])) {
            $like = '%' . addcslashes(mb_strtolower($f['q']), '%_\\') . '%';
            $query->where(fn ($w) => $w->whereRaw('lower(r.number) LIKE ?', [$like])->orWhereRaw('lower(COALESCE(i.name, \'\')) LIKE ?', [$like])
                ->orWhereRaw('lower(COALESCE(i.code, \'\')) LIKE ?', [$like])->orWhereRaw('lower(COALESCE(i.part_number, \'\')) LIKE ?', [$like])
                ->orWhereRaw('lower(COALESCE(r.note, \'\')) LIKE ?', [$like])
                ->orWhereExists(fn ($x) => $x->from('pur_rfq_lines as rl')->whereColumn('rl.rfq_id', 'r.rfq_id')->whereRaw('lower(COALESCE(rl.description, \'\')) LIKE ?', [$like])));
        }
        if (! empty($f['from'])) {
            $query->whereDate('r.created_at', '>=', $f['from']);
        }
        if (! empty($f['to'])) {
            $query->whereDate('r.created_at', '<=', $f['to']);
        }

        $custom = $user->can('purchase.request.custom');

        return Inertia::render('purchase/Requests', [
            'vendors' => $custom ? DB::table('inv_suppliers')->whereNull('deleted_at')->where('is_active', true)->orderBy('name')->get(['id', 'name']) : [],
            'filters' => ['status' => $status, 'q' => $f['q'] ?? '', 'from' => $f['from'] ?? '', 'to' => $f['to'] ?? ''],
            'rows' => $query->orderByDesc('r.id')->limit(500)->get([
                'r.uuid', 'r.number', 'r.quantity', 'r.needed_by', 'r.note', 'r.status', 'r.source', 'r.source_ref', 'r.created_at', 'r.closed_at',
                'r.requested_by as requested_by_id', 'u.name as requested_by', 'cu.name as closed_by',
                'i.uuid as item_uuid', 'i.code', 'i.name', 'i.part_number', 'i.unit_code', 'r.approved_at', 'au.name as approved_by',
                DB::raw('CASE WHEN i.id IS NULL THEN NULL ELSE ' . Demand::thumbSql() . ' END AS image_uuid'),
                // custom request: its RFQ (vendor, status), its lines and the PO made from it
                'r.custom_kind', 'q.uuid as rfq_uuid', 'q.number as rfq_number', 'q.status as rfq_status', 's.name as vendor',
                DB::raw("(SELECT json_agg(json_build_object('description', rl.description, 'quantity', rl.quantity, 'unit', rl.unit) ORDER BY rl.sort, rl.id)
                          FROM pur_rfq_lines rl WHERE rl.rfq_id = r.rfq_id) AS custom_lines"),
                DB::raw('(SELECT p.uuid FROM pur_pos p WHERE p.rfq_id = r.rfq_id ORDER BY p.id DESC LIMIT 1) AS po_uuid'),
                DB::raw('(SELECT p.number FROM pur_pos p WHERE p.rfq_id = r.rfq_id ORDER BY p.id DESC LIMIT 1) AS po_number'),
            ])->map(function ($r) {
                $r->quantity = Num::plain($r->quantity);
                $r->custom_lines = array_map(fn ($l) => ['description' => $l['description'], 'quantity' => Num::plain((string) $l['quantity']), 'unit' => $l['unit']],
                    json_decode((string) ($r->custom_lines ?? '[]'), true) ?: []);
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
        $row = DB::table('pur_requests')->where('uuid', $uuid)->where('status', 'open')->first(['id', 'number', 'version', 'custom_kind']);
        abort_if($row === null || $row->custom_kind !== null, 404);   // custom requests never go to the deficit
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
        $row = DB::table('pur_requests')->where('uuid', $uuid)->first(['id', 'requested_by', 'version', 'rfq_id', 'custom_kind']);
        abort_if($row === null, 404);
        abort_unless((int) $row->requested_by === (int) $request->user()->id || $request->user()->can('purchase.request.manage'), 403);

        $this->guardWrite(function () use ($row, $data, $request): void {
            $this->updateVersioned('pur_requests', (int) $row->id, (int) $row->version, [
                'status' => $data['status'],
                'closed_by' => $data['status'] === 'open' ? null : $request->user()->id,
                'closed_at' => $data['status'] === 'open' ? null : now(),
                'updated_at' => now(),
            ]);
            // custom request: its RFQ goes with it (not one already made into a PO)
            if ($row->rfq_id !== null && $data['status'] === 'cancelled') {
                DB::table('pur_rfqs')->where('id', $row->rfq_id)->whereIn('status', ['draft', 'sent', 'quoted'])->update(['status' => 'cancelled', 'updated_at' => now()]);
            } elseif ($row->rfq_id !== null && $data['status'] === 'open') {
                DB::table('pur_rfqs')->where('id', $row->rfq_id)->where('status', 'cancelled')->update(['status' => 'draft', 'updated_at' => now()]);
            }
        });

        return back()->with('success', 'Request updated.');
    }
}
