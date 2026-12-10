<?php

declare(strict_types=1);

namespace Modules\Production\Http\Controllers;

use App\Core\Http\Concerns\HandlesDatabaseWrites;
use App\Core\Support\Attachments;
use App\Core\Support\Settings;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Production\Services\ProductionStock;
use Modules\Production\Services\AsterWorkOrders;
use Modules\Production\Services\WoService;

/**
 * Work orders. Draft -> "Order parts" (demand goes to Purchase) -> production (8b)
 * -> done. Cancel: head of production; delete: Super Admin, before production starts.
 */
final class WorkOrderController extends Controller
{
    use HandlesDatabaseWrites;

    public const STATUSES = [
        'draft' => 'Draft', 'parts_ordered' => 'Parts ordered', 'in_production' => 'In production', 'done' => 'Done', 'cancelled' => 'Cancelled',
    ];
    public const PRIORITIES = [0 => 'Normal', 1 => 'Urgent', 2 => 'Super urgent'];

    public function __construct(private readonly WoService $wo, private readonly ProductionStock $stock)
    {
    }

    public function index(Request $request): Response
    {
        $f = $request->validate([
            'status' => ['nullable', Rule::in(['active', 'closed', 'cancelled', 'all', ...array_keys(self::STATUSES)])],
            'q' => ['nullable', 'string', 'max:100'],
            'priority' => ['nullable', Rule::in(['', '0', '1', '2'])],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
        ]);
        $status = $f['status'] ?? 'active';

        $query = DB::table('prd_work_orders as w')
            ->join('inv_items as i', 'i.id', '=', 'w.item_id')
            ->join('prd_bom_revisions as r', 'r.id', '=', 'w.bom_revision_id')
            ->leftJoin('prd_stages as st', 'st.id', '=', 'w.stage_id')
            ->leftJoin('users as u', 'u.id', '=', 'w.created_by')
            ->leftJoin('files as fl', 'fl.id', '=', 'i.image_file_id');
        match ($status) {
            'active' => $query->whereIn('w.status', ['draft', 'parts_ordered', 'in_production']),
            'closed' => $query->where('w.status', 'done'),
            'all' => null,
            default => $query->where('w.status', $status),
        };
        if (($f['priority'] ?? '') !== '') {
            $query->where('w.priority', (int) $f['priority']);
        }
        if (! empty($f['q'])) {
            $like = '%' . addcslashes(mb_strtolower($f['q']), '%_\\') . '%';
            $query->where(fn ($w) => $w->whereRaw('lower(w.number) LIKE ?', [$like])->orWhereRaw('lower(i.name) LIKE ?', [$like])
                ->orWhereRaw('lower(i.code) LIKE ?', [$like])->orWhereRaw('lower(COALESCE(i.part_number, \'\')) LIKE ?', [$like])
                ->orWhereRaw('lower(COALESCE(w.source_ref, \'\')) LIKE ?', [$like]));
        }
        if (! empty($f['from'])) {
            $query->whereDate('w.created_at', '>=', $f['from']);
        }
        if (! empty($f['to'])) {
            $query->whereDate('w.created_at', '<=', $f['to']);
        }

        $rows = $query->orderByRaw("w.status IN ('draft', 'parts_ordered', 'in_production') DESC")
            ->orderByDesc('w.priority')->orderByRaw('w.due_date NULLS LAST')->orderByDesc('w.id')->limit(500)
            ->get([
                'w.uuid', 'w.number', 'w.status', 'w.priority', 'w.quantity', 'w.started_quantity', 'w.completed_quantity', 'w.due_date',
                'w.created_at', 'r.revision', 'st.name as stage', 'u.name as created_by', 'w.id', 'w.set_id', 'w.source_ref', 'w.rnd_status',
                DB::raw('(SELECT pw.number FROM prd_work_orders pw WHERE pw.id = w.parent_wo_id) AS parent_number'),
                'i.code', 'i.name', 'i.part_number',
                DB::raw('COALESCE(fl.uuid, inv_default_image_uuid(i.package_id, i.category_id)) AS image_uuid'),
                DB::raw('(SELECT count(*) FROM prd_wo_lines l WHERE l.wo_id = w.id AND NOT l.is_skipped
                           -- free stock = stock − parts reserved by other work orders
                           AND COALESCE((SELECT sum(quantity) FROM inv_stock_levels sl WHERE sl.item_id = l.item_id), 0)
                               - COALESCE((SELECT sum(r.quantity) FROM prd_reservations r WHERE r.item_id = l.item_id AND r.wo_id <> w.id), 0)
                               < l.quantity_per * (w.quantity - w.started_quantity)
                           -- made by a linked sub-assembly WO: not "missing"
                           AND NOT EXISTS (SELECT 1 FROM prd_work_orders c WHERE c.parent_wo_id = w.id AND c.item_id = l.item_id AND c.status <> \'cancelled\')) AS short_lines'),
            ])->map(function ($r) {
                $r->thumb = $r->image_uuid ? route('inventory.files.show', [$r->image_uuid, 'thumb']) : null;
                foreach (['quantity', 'started_quantity', 'completed_quantity'] as $k) {
                    $r->{$k} = WoService::plain($r->{$k});
                }
                unset($r->image_uuid);

                return $r;
            });

        // linked WOs (product + sub-assemblies) next to each other, the product WO first
        $rows = $this->groupSets($rows->all());

        return Inertia::render('production/WorkOrders', [
            'filters' => ['status' => $status, 'q' => $f['q'] ?? '', 'priority' => $f['priority'] ?? '', 'from' => $f['from'] ?? '', 'to' => $f['to'] ?? ''],
            'rows' => $rows,
            'statuses' => self::STATUSES,
            'priorities' => self::PRIORITIES,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'item_uuid' => ['required', 'uuid'],
            'quantity' => ['required', 'numeric', 'gt:0', 'max:99999999'],
            'due_date' => ['nullable', 'date'],
            'priority' => ['required', Rule::in([0, 1, 2])],
            'instructions' => ['nullable', 'string', 'max:20000'],
            'subs' => ['nullable', 'array', 'max:50'],
        ]);
        $product = DB::table('inv_items')->where('uuid', $data['item_uuid'])->whereNull('deleted_at')->first(['id', 'name', 'is_assembly']);
        abort_if($product === null, 404);
        $subs = WoService::cleanSubs($data['subs'] ?? []);

        $uuid = $this->guardWrite(function () use ($data, $product, $request, $subs): string {
            try {
                $id = $this->wo->createSet((int) $product->id, (string) $data['quantity'], $subs, $data['due_date'] ?? null, (int) $data['priority'],
                    $data['instructions'] ?? null, (int) $request->user()->id);
            } catch (ValidationException $e) {
                throw ValidationException::withMessages(['item_uuid' => $e->errors()['general'][0] ?? 'No BOM.']);
            }

            return (string) DB::table('prd_work_orders')->where('id', $id)->value('uuid');
        });

        return redirect()->route('production.wos.show', $uuid)->with('success', $subs
            ? 'Work orders created (product + sub-assemblies, linked). Check the substitutes, then "Order parts" in each.'
            : 'Work order created. Check the substitutes, then "Order parts".');
    }

    /** Sub-assemblies (parts with their own BOM) of a product, for the quantities of linked WOs. */
    public function plan(Request $request): \Illuminate\Http\JsonResponse
    {
        $uuid = (string) $request->validate(['item' => ['required', 'uuid']])['item'];
        $item = DB::table('inv_items')->where('uuid', $uuid)->whereNull('deleted_at')->first(['id']);
        abort_if($item === null, 404);

        return response()->json(['nodes' => $this->wo->plan((int) $item->id)]);
    }

    /**
     * @param list<object> $rows
     * @return list<object>
     */
    private function groupSets(array $rows): array
    {
        $bySet = [];
        foreach ($rows as $r) {
            if ($r->set_id) {
                $bySet[(int) $r->set_id][] = $r;
            }
        }
        $out = [];
        $done = [];
        foreach ($rows as $r) {
            if (! $r->set_id) {
                $out[] = $r;
                continue;
            }
            $set = (int) $r->set_id;
            if (isset($done[$set])) {
                continue;
            }
            $done[$set] = true;
            $members = $bySet[$set];
            usort($members, fn ($a, $b) => [(int) $a->id !== $set, (int) $a->id] <=> [(int) $b->id !== $set, (int) $b->id]);
            $n = count($members);
            foreach ($members as $i => $m) {
                $m->set_pos = $n === 1 ? 'single' : ($i === 0 ? 'first' : ($i === $n - 1 ? 'last' : 'middle'));
                $out[] = $m;
            }
        }
        foreach ($out as $r) {
            unset($r->id);
        }

        return $out;
    }

    public function show(Request $request, string $uuid): Response
    {
        $wo = $this->find($uuid);
        $this->wo->sync((int) $wo->id); // follow BOM changes until production starts
        $wo = $this->find($uuid);
        $user = $request->user();
        $product = DB::table('inv_items as i')->leftJoin('files as fl', 'fl.id', '=', 'i.image_file_id')->where('i.id', $wo->item_id)
            ->first(['i.uuid', 'i.code', 'i.name', 'i.part_number', 'i.unit_code',
                DB::raw('COALESCE(fl.uuid, inv_default_image_uuid(i.package_id, i.category_id)) AS image_uuid')]);
        $bom = DB::table('prd_bom_revisions as r')->join('prd_boms as b', 'b.id', '=', 'r.bom_id')->where('r.id', $wo->bom_revision_id)
            ->first(['b.id', 'b.instructions', 'r.revision', 'r.is_current']);
        $started = (float) $wo->started_quantity > 0;
        $running = in_array($wo->status, ['draft', 'parts_ordered', 'in_production'], true);
        $remaining = (float) $wo->quantity - (float) $wo->started_quantity;
        $execute = $user->can('production.wo.execute');

        return Inertia::render('production/WorkOrderShow', [
            'wo' => [
                'uuid' => $wo->uuid, 'number' => $wo->number, 'status' => $wo->status, 'priority' => (int) $wo->priority,
                'quantity' => WoService::plain($wo->quantity), 'started_quantity' => WoService::plain($wo->started_quantity),
                'completed_quantity' => WoService::plain($wo->completed_quantity), 'due_date' => $wo->due_date,
                'instructions' => $wo->instructions, 'version' => $wo->version, 'created_at' => $wo->created_at,
                'parts_ordered_at' => $wo->parts_ordered_at, 'revision' => $bom->revision, 'revision_is_current' => (bool) $bom->is_current,
                'source_ref' => $wo->source_ref, 'stage' => DB::table('prd_stages')->where('id', $wo->stage_id)->value('name'),
            ],
            'product' => [
                'uuid' => $product->uuid, 'code' => $product->code, 'name' => $product->name, 'part_number' => $product->part_number, 'unit' => $product->unit_code,
                'image' => $product->image_uuid ? route('inventory.files.show', [$product->image_uuid, 'large']) : null,
            ],
            'lines' => $this->wo->lines($wo, $user->can('inventory.price.view')),
            // linked WOs: the product WO and its sub-assembly WOs
            'rnd' => $this->wo->rnd($wo),
            'aster' => app(AsterWorkOrders::class)->badge((int) $wo->id, (string) $wo->number),
            'set' => $wo->set_id ? DB::table('prd_work_orders as w')->join('inv_items as i', 'i.id', '=', 'w.item_id')
                ->where('w.set_id', $wo->set_id)->orderByRaw('w.id <> ?', [$wo->set_id])->orderBy('w.id')
                ->get(['w.uuid', 'w.number', 'w.status', 'w.quantity', 'w.completed_quantity', 'i.name', 'i.part_number',
                    DB::raw('w.id = w.set_id AS is_top'), DB::raw('w.id = ' . (int) $wo->id . ' AS is_this'),
                    DB::raw('w.parent_wo_id = ' . (int) $wo->id . ' AS is_child'), DB::raw('w.id = ' . (int) ($wo->parent_wo_id ?? 0) . ' AS is_parent')])
                ->map(fn ($r) => tap($r, function () use ($r): void {
                    $r->quantity = WoService::plain($r->quantity);
                    $r->completed_quantity = WoService::plain($r->completed_quantity);
                })) : [],
            'bomInstructions' => $bom->instructions,
            'bomFiles' => Attachments::list('prd_bom_files', 'bom_id', (int) $bom->id),
            'files' => Attachments::list('prd_wo_files', 'wo_id', (int) $wo->id),
            // files that Sales attached to the sales order(s) of this work order (also later, during production)
            'soFiles' => $this->salesOrderFiles((int) $wo->id),
            'events' => DB::table('prd_wo_events as e')->leftJoin('users as u', 'u.id', '=', 'e.user_id')->leftJoin('prd_stages as s', 's.id', '=', 'e.stage_id')
                ->where('e.wo_id', $wo->id)->orderByDesc('e.id')
                ->get(['e.event', 'e.quantity', 'e.note', 'e.created_at', 'u.name as user', 's.name as stage'])
                ->map(fn ($e) => tap($e, fn () => $e->quantity = WoService::plain($e->quantity))),
            'statuses' => self::STATUSES,
            'priorities' => self::PRIORITIES,
            'stages' => DB::table('prd_stages')->where('is_active', true)->orderBy('sort')->get(['id', 'name']),
            'startCheck' => $running && $remaining > 0 ? $this->stock->check($wo, $remaining) + ['remaining' => WoService::plain($remaining)] : null,
            'can' => [
                'start' => $execute && $running && $remaining > 0,
                'stage' => $execute && $running,
                'complete' => $execute && $wo->status === 'in_production',
                'edit' => $user->can('production.wo.create') && in_array($wo->status, ['draft', 'parts_ordered'], true) && ! $started,
                'skip' => $user->can('production.wo.execute') && in_array($wo->status, ['draft', 'parts_ordered'], true) && ! $started,
                'order' => $user->can('production.wo.create') && $wo->status === 'draft',
                'rndSend' => $user->can('production.wo.create') && $wo->status === 'draft',
                'cancel' => $user->can('production.wo.cancel') && $running,
                'delete' => (bool) $user->is_super_admin && ! $started && $wo->status !== 'done',
                'files' => $user->can('production.wo.create') && ! in_array($wo->status, ['done', 'cancelled'], true),
                'price' => $user->can('inventory.price.view'),
                'serials' => $user->can('production.serial.manage') && $wo->status !== 'cancelled',
            ],
        ]);
    }

    /** Header + chosen substitutes + skipped optional parts. */
    public function update(Request $request, string $uuid): RedirectResponse
    {
        $wo = $this->find($uuid);
        $this->editable($wo);
        $user = $request->user();
        $manager = $user->can('production.wo.create');
        abort_unless($manager || $user->can('production.wo.execute'), 403);

        $data = $request->validate([
            'version' => ['required', 'integer'],
            'quantity' => [Rule::requiredIf($manager), 'numeric', 'gt:0', 'max:99999999'],
            'due_date' => ['nullable', 'date'],
            'priority' => [Rule::requiredIf($manager), Rule::in([0, 1, 2])],
            'instructions' => ['nullable', 'string', 'max:20000'],
            'lines' => ['array'],
            'lines.*.id' => ['required', 'integer'],
            'lines.*.item_id' => ['required', 'integer'],
            'lines.*.is_skipped' => ['required', 'boolean'],
        ]);

        $this->guardWrite(function () use ($wo, $data, $manager, $user): void {
            $header = ['updated_at' => now()];
            if ($manager) {
                $header += ['quantity' => $data['quantity'], 'due_date' => $data['due_date'] ?? null, 'priority' => (int) $data['priority'],
                    'instructions' => $data['instructions'] ?? null];
            }
            $this->updateVersioned('prd_work_orders', (int) $wo->id, (int) $data['version'], $header);

            $lines = DB::table('prd_wo_lines')->where('wo_id', $wo->id)->get()->keyBy('id');
            $candidates = $this->wo->candidates($lines->pluck('bom_item_id')->map(fn ($v) => (int) $v)->all());
            foreach ($data['lines'] ?? [] as $l) {
                $line = $lines[$l['id']] ?? null;
                if ($line === null) {
                    continue;
                }
                $change = [];
                if ($line->is_optional && (bool) $l['is_skipped'] !== (bool) $line->is_skipped) {
                    $change['is_skipped'] = (bool) $l['is_skipped'];   // only optional parts can be skipped
                }
                if ($manager && (int) $l['item_id'] !== (int) $line->item_id) {
                    $allowed = array_map(fn ($c) => (int) $c->id, $candidates[(int) $line->bom_item_id] ?? []);
                    if (! in_array((int) $l['item_id'], $allowed, true)) {
                        throw ValidationException::withMessages(['general' => 'Only the BOM part or one of its substitutes can be chosen.']);
                    }
                    $change['item_id'] = (int) $l['item_id'];
                }
                if ($change !== []) {
                    DB::table('prd_wo_lines')->where('id', $line->id)->update($change + ['updated_at' => now()]);
                }
            }
            $this->wo->event((int) $wo->id, 'edited', (int) $user->id);
        });

        return back()->with('success', 'Work order saved.');
    }

    /** "Order parts": the demand of this WO goes to the Production Deficit in Purchase. */
    /**
     * "Order parts": the demand goes to Purchase. For linked WOs (product + sub-assemblies) the other
     * draft WOs of the set can be ordered at the same time ("also" = their uuids, chosen in the popup).
     */
    public function orderParts(Request $request, string $uuid): RedirectResponse
    {
        $wo = $this->find($uuid);
        $data = $request->validate([
            'version' => ['required', 'integer'],
            'this' => ['nullable', 'boolean'],               // false = only the linked WOs, not this one
            'also' => ['nullable', 'array', 'max:50'],
            'also.*' => ['uuid'],
        ]);
        $withThis = $data['this'] ?? true;
        if ($withThis && $wo->status !== 'draft') {
            throw ValidationException::withMessages(['general' => 'Parts were already ordered for this work order.']);
        }
        $also = collect();
        if (! empty($data['also'])) {
            if (! $wo->set_id) {
                throw ValidationException::withMessages(['general' => 'This work order has no linked work orders.']);
            }
            $also = DB::table('prd_work_orders')->whereIn('uuid', $data['also'])->where('set_id', $wo->set_id)->where('id', '<>', $wo->id)
                ->where('status', 'draft')->get(['id', 'number']);
            if ($also->count() !== count(array_unique($data['also']))) {
                throw ValidationException::withMessages(['general' => 'Some linked work order changed in the meantime. Reload the page.']);
            }
        }
        if (! $withThis && $also->isEmpty()) {
            throw ValidationException::withMessages(['general' => 'Choose at least one work order.']);
        }
        if (! $this->wo->rndAllowsOrder($wo)) {
            throw ValidationException::withMessages(['general' => 'This product needs R & D approval before the parts can be ordered. Use "Send to R & D approval".']);
        }
        $userId = (int) $request->user()->id;
        $this->guardWrite(function () use ($wo, $data, $withThis, $also, $userId): void {
            if ($withThis) {
                $this->updateVersioned('prd_work_orders', (int) $wo->id, (int) $data['version'], ['status' => 'parts_ordered', 'parts_ordered_at' => now(), 'updated_at' => now()]);
                $this->wo->event((int) $wo->id, 'parts_ordered', $userId, $also->isNotEmpty() ? 'Together with ' . $also->pluck('number')->implode(', ') : null);
            }
            foreach ($also as $other) {
                $changed = DB::table('prd_work_orders')->where('id', $other->id)->where('status', 'draft')
                    ->update(['status' => 'parts_ordered', 'parts_ordered_at' => now(), 'updated_at' => now()]);
                if ($changed !== 1) {
                    throw ValidationException::withMessages(['general' => "{$other->number} changed in the meantime. Reload the page."]);
                }
                $this->wo->event((int) $other->id, 'parts_ordered', $userId, "Ordered from {$wo->number}");
            }
        });
        $numbers = collect($withThis ? [$wo->number] : [])->merge($also->pluck('number'))->implode(', ');

        return back()->with('success', "Parts ordered ({$numbers}): what is missing is in the Production Deficit list in Purchase now.");
    }

    /** "Send to R & D approval": the whole set (top WO) waits in the R & D list. */
    public function sendToRnd(Request $request, string $uuid): RedirectResponse
    {
        $wo = $this->find($uuid);
        $request->validate(['version' => ['required', 'integer']]);
        if ($wo->status !== 'draft') {
            throw ValidationException::withMessages(['general' => 'Only a draft work order can be sent to R & D.']);
        }
        $rnd = $this->wo->rnd($wo);
        if (! $rnd['required']) {
            throw ValidationException::withMessages(['general' => 'This product does not need R & D approval.']);
        }
        if (in_array($rnd['status'], ['pending', 'approved'], true)) {
            throw ValidationException::withMessages(['general' => $rnd['status'] === 'pending' ? 'Already waiting for R & D approval.' : 'Already approved by R & D.']);
        }
        $topId = (int) ($wo->set_id ?: $wo->id);
        $this->guardWrite(function () use ($topId, $request): void {
            DB::table('prd_work_orders')->where('id', $topId)->update([
                'rnd_status' => 'pending', 'rnd_requested_at' => now(), 'rnd_requested_by' => $request->user()->id, 'rnd_note' => null, 'updated_at' => now(),
            ]);
            $this->wo->event($topId, 'rnd_requested', (int) $request->user()->id);
        });

        return back()->with('success', 'Sent to R & D for approval. The parts can be ordered after the approval.');
    }

    /** Back to draft: the demand is taken back from Purchase (e.g. substitutes must be changed). */
    public function backToDraft(Request $request, string $uuid): RedirectResponse
    {
        $wo = $this->find($uuid);
        if ($wo->status !== 'parts_ordered' || (float) $wo->started_quantity > 0) {
            throw ValidationException::withMessages(['general' => 'Not possible in this state.']);
        }
        $version = (int) $request->validate(['version' => ['required', 'integer']])['version'];
        $this->guardWrite(function () use ($wo, $version, $request): void {
            $this->updateVersioned('prd_work_orders', (int) $wo->id, $version, ['status' => 'draft', 'updated_at' => now()]);
            $this->wo->event((int) $wo->id, 'reopened', (int) $request->user()->id, 'Back to draft – demand removed from Purchase');
        });

        return back()->with('success', 'Back to draft. The parts are no longer in the deficit list.');
    }

    /** Cancel: before the start simply cancelled; after the start the parts of the units not finished go back to stock. */
    public function cancel(Request $request, string $uuid): RedirectResponse
    {
        $data = $request->validate(['version' => ['required', 'integer'], 'note' => ['nullable', 'string', 'max:500']]);
        $wo = $this->find($uuid);
        $this->guardWrite(function () use ($uuid, $data, $request): void {
            $wo = $this->locked($uuid, (int) $data['version'], ['draft', 'parts_ordered', 'in_production']);
            if ((float) $wo->started_quantity > 0) {
                $this->stock->cancelStarted($wo, (int) $request->user()->id, $data['note'] ?? null);
            } else {
                DB::table('prd_work_orders')->where('id', $wo->id)->update(['status' => 'cancelled', 'closed_at' => now(), 'updated_at' => now()]);
                $this->wo->event((int) $wo->id, 'cancelled', (int) $request->user()->id, $data['note'] ?? null);
            }
        });

        return back()->with('success', "Work order {$wo->number} cancelled.");
    }

    /** Start production (all or a part): parts are taken from stock, the parts list is frozen. */
    public function start(Request $request, string $uuid): RedirectResponse
    {
        $data = $request->validate(['version' => ['required', 'integer'], 'quantity' => ['required', 'numeric', 'gt:0', 'max:99999999']]);
        $wo = $this->find($uuid);
        $this->guardWrite(function () use ($uuid, $data, $request): void {
            $wo = $this->locked($uuid, (int) $data['version'], ['draft', 'parts_ordered', 'in_production']);
            $remaining = (float) $wo->quantity - (float) $wo->started_quantity;
            if ((float) $data['quantity'] > $remaining + 1e-9) {
                throw ValidationException::withMessages(['quantity' => 'At most ' . WoService::plain($remaining) . ' can still be started.']);
            }
            $this->wo->sync((int) $wo->id); // last BOM state before freezing
            $this->stock->start($wo, (float) $data['quantity'], (int) $request->user()->id);
        });

        return back()->with('success', "Production started for {$data['quantity']} – parts taken from stock.");
    }

    public function stage(Request $request, string $uuid): RedirectResponse
    {
        $data = $request->validate(['version' => ['required', 'integer'], 'stage_id' => ['required', 'integer', Rule::exists('prd_stages', 'id')->where('is_active', true)]]);
        $this->guardWrite(function () use ($uuid, $data, $request): void {
            $wo = $this->locked($uuid, (int) $data['version'], ['draft', 'parts_ordered', 'in_production']);
            DB::table('prd_work_orders')->where('id', $wo->id)->update(['stage_id' => $data['stage_id'], 'updated_at' => now()]);
            $this->wo->event((int) $wo->id, 'stage', (int) $request->user()->id, null, null, (int) $data['stage_id']);
        });

        return back()->with('success', 'Stage saved.');
    }

    /** "Done partial" (products into stock, WO stays open) or "Done" (closes the WO). */
    public function complete(Request $request, string $uuid): RedirectResponse
    {
        $data = $request->validate([
            'version' => ['required', 'integer'],
            'quantity' => ['required', 'numeric', 'min:0', 'max:99999999'],
            'final' => ['required', 'boolean'],
            'rest' => ['required_if:final,true', 'nullable', Rule::in(['scrap', 'return'])],
            'note' => ['nullable', 'string', 'max:500'],
        ]);
        if (! $data['final'] && (float) $data['quantity'] <= 0) {
            throw ValidationException::withMessages(['quantity' => 'Enter the quantity finished.']);
        }
        $wo = $this->find($uuid);
        $this->guardWrite(function () use ($uuid, $data, $request): void {
            $wo = $this->locked($uuid, (int) $data['version'], ['in_production']);
            app(\Modules\Production\Services\SerialService::class)->checkForCompletion($wo, (float) $data['quantity']);
            $this->stock->complete($wo, (float) $data['quantity'], (bool) $data['final'], (string) ($data['rest'] ?? 'scrap'), (int) $request->user()->id, $data['note'] ?? null);
        });

        return back()->with('success', $data['final'] ? "Work order {$wo->number} done." : "{$data['quantity']} finished products put into stock.");
    }

    /** Super Admin only, and only before parts were taken from stock. */
    public function destroy(Request $request, string $uuid): RedirectResponse
    {
        abort_unless((bool) $request->user()->is_super_admin, 403);
        $wo = $this->find($uuid);
        if ((float) $wo->started_quantity > 0 || $wo->status === 'done') {
            throw ValidationException::withMessages(['general' => 'Parts were already taken from stock: cancel instead, the history must stay.']);
        }
        $this->guardWrite(fn () => DB::table('prd_work_orders')->where('id', $wo->id)->delete());

        return redirect()->route('production.wos.index')->with('success', "Work order {$wo->number} deleted.");
    }

    public function upload(Request $request, string $uuid): RedirectResponse
    {
        $wo = $this->find($uuid);
        $request->validate(['file' => ['required', 'file', 'max:' . Attachments::MAX_KB]]);
        $this->guardWrite(function () use ($request, $wo): void {
            $fileId = Attachments::store($request->file('file'), 'production/wo', (int) $request->user()->id);
            DB::table('prd_wo_files')->insert(['wo_id' => $wo->id, 'file_id' => $fileId, 'sort' => (int) DB::table('prd_wo_files')->where('wo_id', $wo->id)->max('sort') + 1]);
        });

        return back()->with('success', 'File attached.');
    }

    public function detach(string $uuid, string $file): RedirectResponse
    {
        $wo = $this->find($uuid);
        $this->guardWrite(fn () => DB::table('prd_wo_files')->where('wo_id', $wo->id)
            ->where('file_id', DB::table('files')->where('uuid', $file)->value('id'))->delete());

        return back()->with('success', 'File removed.');
    }

    /** @return list<array{order: string, files: list<array<string, mixed>>}> */
    private function salesOrderFiles(int $woId): array
    {
        if (! class_exists(\Modules\Sales\Services\OrderFiles::class)) {
            return [];
        }
        $orders = DB::table('sal_orders')->where('work_order_id', $woId)->orderBy('id')->get(['id', 'number']);
        $files = \Modules\Sales\Services\OrderFiles::list($orders->pluck('id')->map(fn ($v) => (int) $v)->all());

        return $orders->map(fn ($o) => ['order' => $o->number, 'files' => $files[(int) $o->id] ?? []])->filter(fn ($o) => $o['files'] !== [])->values()->all();
    }

    /** Attachments of BOMs and work orders (only files linked to one of them). */
    public function file(string $file)
    {
        $row = DB::table('files as f')->where('f.uuid', $file)
            ->where(fn ($w) => $w->whereExists(fn ($x) => $x->from('prd_bom_files')->whereColumn('file_id', 'f.id'))
                ->orWhereExists(fn ($x) => $x->from('prd_wo_files')->whereColumn('file_id', 'f.id')))
            ->first(['f.disk', 'f.path', 'f.original_name', 'f.mime_type']);
        abort_if($row === null, 404);

        return Attachments::response($row);
    }

    // ------------------------------------------------------------------

    private function find(string $uuid): object
    {
        $wo = DB::table('prd_work_orders')->where('uuid', $uuid)->first();
        abort_if($wo === null, 404);

        return $wo;
    }

    /** Lock the WO row for the change and check nobody changed it in the meantime. */
    private function locked(string $uuid, int $version, array $statuses): object
    {
        $wo = DB::table('prd_work_orders')->where('uuid', $uuid)->lockForUpdate()->first();
        abort_if($wo === null, 404);
        if ((int) $wo->version !== $version) {
            throw ValidationException::withMessages(['general' => 'Someone else changed this work order in the meantime. Reload the page.']);
        }
        if (! in_array($wo->status, $statuses, true)) {
            throw ValidationException::withMessages(['general' => 'Not possible: the work order is ' . strtolower(self::STATUSES[$wo->status]) . '.']);
        }

        return $wo;
    }

    private function editable(object $wo): void
    {
        if (! in_array($wo->status, ['draft', 'parts_ordered'], true) || (float) $wo->started_quantity > 0) {
            throw ValidationException::withMessages(['general' => 'Production has started: the parts list is frozen.']);
        }
    }

    public static function multiWarehouse(): bool
    {
        return (bool) Settings::get('production', 'multi_warehouse', false);
    }
}
