<?php

declare(strict_types=1);

namespace Modules\Production\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Work order lines: a copy of the BOM revision with the part actually used
 * (BOM part or a substitute). Until production starts the lines follow the BOM;
 * chosen substitutes and skipped optional parts are kept.
 */
final class WoService
{
    /**
     * Parts that can be used for each BOM part: the part itself and its substitutes,
     * best first (preferred, then most in stock).
     *
     * "reserved" = reserved by other work orders (parts ordered, not taken from stock yet), "free" = stock − reserved.
     *
     * @param list<int> $bomItemIds
     * @param int|null $exceptWo the reservations of this work order are not counted (it is the one being chosen for)
     * @return array<int, list<object>> bom item id => candidates {id, uuid, code, name, part_number, is_preferred, stock, reserved, free, is_original}
     */
    public function candidates(array $bomItemIds, ?int $exceptWo = null): array
    {
        $except = (int) ($exceptWo ?? 0);
        if ($bomItemIds === []) {
            return [];
        }
        $ids = implode(',', array_map('intval', array_unique($bomItemIds)));
        $rows = DB::select("
            SELECT c.bom_item_id, i.id, i.uuid, i.code, i.name, i.part_number, i.status, i.is_preferred, i.unit_code,
                   COALESCE((SELECT sum(quantity) FROM inv_stock_levels sl WHERE sl.item_id = i.id), 0) AS stock,
                   COALESCE((SELECT sum(r.quantity) FROM prd_reservations r WHERE r.item_id = i.id AND r.wo_id <> {$except}), 0) AS reserved,
                   (i.id = c.bom_item_id) AS is_original
              FROM (SELECT id AS bom_item_id, id AS candidate_id FROM inv_items WHERE id IN ({$ids})
                    UNION
                    SELECT item_id, substitute_id FROM inv_item_substitutes_resolved WHERE item_id IN ({$ids})) c
              JOIN inv_items i ON i.id = c.candidate_id AND i.deleted_at IS NULL
             ORDER BY c.bom_item_id, i.is_preferred DESC, stock DESC, (i.id = c.bom_item_id) DESC, i.code_number");

        $result = [];
        foreach ($rows as $r) {
            $r->free = (float) $r->stock - (float) $r->reserved;
            $result[(int) $r->bom_item_id][] = $r;
        }

        return $result;
    }

    /**
     * Order chosen in the BOM for its lines: bom line id => [item id => rank] (1 = preferred).
     *
     * @param list<int> $bomLineIds
     * @return array<int, array<int, int>>
     */
    public function ranks(array $bomLineIds): array
    {
        $out = [];
        if ($bomLineIds !== []) {
            foreach (DB::table('prd_bom_line_priorities')->whereIn('bom_line_id', array_unique($bomLineIds))->get() as $r) {
                $out[(int) $r->bom_line_id][(int) $r->item_id] = (int) $r->rank;
            }
        }

        return $out;
    }

    /**
     * The part and its substitutes in the order of preference for one BOM line:
     * the order set in the BOM; without it (or for parts not in it) the BOM part first,
     * then preferred items, then the most free stock.
     *
     * @param list<object> $candidates of one BOM part (from candidates())
     * @param array<int, int> $rank item id => rank
     * @return list<object>
     */
    public static function ordered(array $candidates, array $rank): array
    {
        $pos = array_flip(array_map(fn ($c) => (int) $c->id, $candidates));
        usort($candidates, fn ($a, $b) => [
            $rank[(int) $a->id] ?? PHP_INT_MAX, $a->is_original ? 0 : 1, $a->is_preferred ? 0 : 1, -(float) ($a->free ?? $a->stock), $pos[(int) $a->id],
        ] <=> [
            $rank[(int) $b->id] ?? PHP_INT_MAX, $b->is_original ? 0 : 1, $b->is_preferred ? 0 : 1, -(float) ($b->free ?? $b->stock), $pos[(int) $b->id],
        ]);

        return $candidates;
    }

    /**
     * Part for a new WO line: the most preferred one with enough FREE stock (stock − reserved by other
     * work orders) for the whole quantity; when none has enough, the most preferred one.
     * Inactive items only when nothing else.
     *
     * @param list<object> $ordered from ordered()
     */
    public static function choose(array $ordered, float $needed, int $fallback): int
    {
        $active = array_values(array_filter($ordered, fn ($c) => ($c->status ?? 'active') !== 'inactive'));
        foreach ($active as $c) {
            if ((float) ($c->free ?? $c->stock) >= $needed) {
                return (int) $c->id;
            }
        }

        return (int) ($active[0]->id ?? $ordered[0]->id ?? $fallback);
    }

    public function defaultChoice(int $bomItemId, array $candidates, array $rank = [], float $needed = 0): int
    {
        return self::choose(self::ordered($candidates[$bomItemId] ?? [], $rank), $needed, $bomItemId);
    }

    /** Fill / update the lines of a work order from its BOM revision (only before production starts). */
    public function sync(int $woId): void
    {
        $wo = DB::table('prd_work_orders')->where('id', $woId)->first(['id', 'bom_revision_id', 'quantity', 'started_quantity', 'status']);
        if ($wo === null || (float) $wo->started_quantity > 0 || ! in_array($wo->status, ['draft', 'parts_ordered'], true)) {
            return;
        }

        $bomLines = DB::table('prd_bom_lines')->where('revision_id', $wo->bom_revision_id)->orderBy('sort')->orderBy('id')->get();
        $existing = DB::table('prd_wo_lines')->where('wo_id', $woId)->get()->keyBy('bom_line_id');
        $candidates = $this->candidates($bomLines->pluck('item_id')->map(fn ($v) => (int) $v)->all(), $woId);
        $ranks = $this->ranks($bomLines->pluck('id')->map(fn ($v) => (int) $v)->all());
        $toMake = (float) $wo->quantity - (float) $wo->started_quantity;
        $choice = fn ($bl) => $this->defaultChoice((int) $bl->item_id, $candidates, $ranks[(int) $bl->id] ?? [], (float) $bl->quantity * $toMake);

        $keep = [];
        foreach ($bomLines as $bl) {
            $line = $existing[$bl->id] ?? null;
            $data = [
                'bom_item_id' => $bl->item_id,
                'designators' => $bl->designators,
                'quantity_per' => $bl->quantity,
                'is_optional' => $bl->is_optional,
                'sort' => $bl->sort,
                'updated_at' => now(),
            ];
            if ($line === null) {
                $keep[] = DB::table('prd_wo_lines')->insertGetId($data + [
                    'wo_id' => $woId, 'bom_line_id' => $bl->id, 'item_id' => $choice($bl),
                ]);
                continue;
            }
            $keep[] = $line->id;
            $allowed = array_map(fn ($c) => (int) $c->id, $candidates[(int) $bl->item_id] ?? []);
            if ((int) $line->bom_item_id !== (int) $bl->item_id || ! in_array((int) $line->item_id, $allowed, true)) {
                $data['item_id'] = $choice($bl); // other part in the BOM, or the substitute was removed: choose again
            }
            if (! $bl->is_optional) {
                $data['is_skipped'] = false;
            }
            DB::table('prd_wo_lines')->where('id', $line->id)->update($data);
        }
        DB::table('prd_wo_lines')->where('wo_id', $woId)->whereNotIn('id', $keep ?: [0])->delete();
    }

    /** After a BOM revision was edited: every work order not started yet follows it. */
    public function syncRevision(int $revisionId): void
    {
        DB::table('prd_work_orders')->where('bom_revision_id', $revisionId)->whereIn('status', ['draft', 'parts_ordered'])
            ->where('started_quantity', 0)->pluck('id')
            ->each(fn ($id) => $this->sync((int) $id));
    }

    /**
     * New work order for a product with the current BOM revision (lines filled from the BOM).
     * Throws a validation error when the product has no BOM with parts.
     */
    public function create(int $itemId, string $quantity, ?string $dueDate, int $priority, ?string $instructions, int $userId,
        string $source = 'manual', ?string $sourceRef = null): int
    {
        $name = (string) DB::table('inv_items')->where('id', $itemId)->value('name');
        $revisionId = DB::table('prd_bom_revisions as r')->join('prd_boms as b', 'b.id', '=', 'r.bom_id')
            ->where('b.item_id', $itemId)->where('r.is_current', true)->value('r.id');
        if ($revisionId === null || ! DB::table('prd_bom_lines')->where('revision_id', $revisionId)->exists()) {
            throw \Illuminate\Validation\ValidationException::withMessages(['general' => "{$name} has no BOM with parts yet."]);
        }
        $warehouseId = DB::table('inv_warehouses')->where('is_default', true)->value('id') ?? DB::table('inv_warehouses')->orderBy('sort')->value('id');

        $id = (int) DB::table('prd_work_orders')->insertGetId([
            'item_id' => $itemId, 'bom_revision_id' => $revisionId, 'quantity' => $quantity, 'due_date' => $dueDate,
            'priority' => $priority, 'instructions' => $instructions, 'warehouse_id' => $warehouseId, 'created_by' => $userId,
            'source' => $source, 'source_ref' => $sourceRef,
        ]);
        $this->sync($id);
        $this->event($id, 'created', $userId, $sourceRef ? "From {$sourceRef}" : null, $quantity);

        return $id;
    }

    /**
     * Sub-assemblies of a product (multi-level BOM): BOM parts that have their own BOM with parts,
     * e.g. the board in a finished product. Flat list in tree order; "parent" = index of the node
     * the part goes into (null = the product itself).
     *
     * @return list<array<string, mixed>>
     */
    public function plan(int $itemId): array
    {
        $nodes = [];
        $walk = function (int $productId, ?int $parent, int $depth, array $seen) use (&$walk, &$nodes): void {
            if ($depth > 5) {
                return;
            }
            $lines = DB::table('prd_bom_lines as l')
                ->join('prd_bom_revisions as r', 'r.id', '=', 'l.revision_id')
                ->join('prd_boms as b', 'b.id', '=', 'r.bom_id')
                ->join('inv_items as i', 'i.id', '=', 'l.item_id')
                ->where('b.item_id', $productId)->where('r.is_current', true)->where('l.is_optional', false)
                // the part has its own BOM with parts = it is made here
                ->whereExists(fn ($q) => $q->from('prd_boms as sb')->join('prd_bom_revisions as sr', fn ($j) => $j->on('sr.bom_id', '=', 'sb.id')->where('sr.is_current', true))
                    ->join('prd_bom_lines as sl', 'sl.revision_id', '=', 'sr.id')->whereColumn('sb.item_id', 'l.item_id'))
                ->groupBy('i.id', 'i.uuid', 'i.code', 'i.name', 'i.part_number', 'i.unit_code')
                ->orderByRaw('min(l.sort)')
                ->get(['i.id', 'i.uuid', 'i.code', 'i.name', 'i.part_number', 'i.unit_code', DB::raw('sum(l.quantity) AS quantity_per'),
                    DB::raw('COALESCE((SELECT sum(quantity) FROM inv_stock_levels sl WHERE sl.item_id = i.id), 0) AS stock'),
                    DB::raw('COALESCE((SELECT quantity FROM prd_in_production p WHERE p.item_id = i.id), 0) AS in_production')]);
            foreach ($lines as $l) {
                if (in_array((int) $l->id, $seen, true)) {
                    continue;   // a BOM that contains itself
                }
                $nodes[] = [
                    'index' => count($nodes), 'parent' => $parent, 'depth' => $depth, 'item_id' => (int) $l->id, 'uuid' => $l->uuid,
                    'code' => $l->code, 'name' => $l->name, 'part_number' => $l->part_number, 'unit_code' => $l->unit_code,
                    'quantity_per' => self::plain($l->quantity_per), 'stock' => self::plain($l->stock), 'in_production' => self::plain($l->in_production),
                ];
                $walk((int) $l->id, count($nodes) - 1, $depth + 1, [...$seen, (int) $l->id]);
            }
        };
        $walk($itemId, null, 1, [$itemId]);

        return $nodes;
    }

    /**
     * Product WO plus the chosen sub-assembly WOs, linked as one set (same source / SO reference).
     *
     * @param array<int|string, mixed> $subs plan index => quantity (only the WOs to create)
     * @return int id of the product WO
     */
    public function createSet(int $itemId, string $quantity, array $subs, ?string $dueDate, int $priority, ?string $instructions, int $userId,
        string $source = 'manual', ?string $sourceRef = null): int
    {
        $rootId = $this->create($itemId, $quantity, $dueDate, $priority, $instructions, $userId, $source, $sourceRef);
        if ($subs === []) {
            return $rootId;
        }
        $plan = $this->plan($itemId);
        $root = DB::table('prd_work_orders as w')->join('inv_items as i', 'i.id', '=', 'w.item_id')->where('w.id', $rootId)->first(['w.number', 'i.name']);
        $created = [];   // plan index => WO id
        foreach ($plan as $node) {
            $qty = $subs[$node['index']] ?? null;
            if ($qty === null || (float) $qty <= 0) {
                continue;
            }
            if ($node['parent'] !== null && ! isset($created[$node['parent']])) {
                throw \Illuminate\Validation\ValidationException::withMessages(['subs' => "{$node['name']}: create the WO of the part it goes into first."]);
            }
            $parentWo = $node['parent'] === null ? $rootId : $created[$node['parent']];
            $parentNumber = (string) DB::table('prd_work_orders')->where('id', $parentWo)->value('number');
            $note = trim(implode("\n", array_filter(["Sub-assembly for {$parentNumber}" . ($parentWo === $rootId ? " ({$root->name})" : ''), $instructions])));
            $id = $this->create($node['item_id'], (string) $qty, $dueDate, $priority, $note, $userId, $source, $sourceRef);
            DB::table('prd_work_orders')->where('id', $id)->update(['parent_wo_id' => $parentWo, 'set_id' => $rootId]);
            $created[$node['index']] = $id;
        }
        if ($created !== []) {
            DB::table('prd_work_orders')->where('id', $rootId)->update(['set_id' => $rootId]);
            $numbers = DB::table('prd_work_orders')->whereIn('id', array_values($created))->orderBy('id')->pluck('number')->implode(', ');
            $this->event($rootId, 'edited', $userId, "Sub-assembly WOs: {$numbers}");
        }

        return $rootId;
    }

    /**
     * Validation rules + clean-up of the sub-assembly quantities sent from the planner.
     *
     * @return array<int, string> plan index => quantity
     */
    public static function cleanSubs(mixed $subs): array
    {
        $out = [];
        foreach ((array) $subs as $index => $qty) {
            if ($qty === null || $qty === '' || ! is_numeric($qty) || (float) $qty <= 0) {
                continue;
            }
            if ((float) $qty > 99999999) {
                throw \Illuminate\Validation\ValidationException::withMessages(['subs' => 'Quantity too large.']);
            }
            $out[(int) $index] = (string) $qty;
        }

        return $out;
    }

    /**
     * R & D approval of a work order: needed when the BOM of the product (or of a linked sub-assembly)
     * is marked "requires R & D approval". One approval for linked WOs, kept on the top WO of the set.
     *
     * @return array{required: bool, status: ?string, top_uuid: string, top_number: string, is_top: bool,
     *               requested_by: ?string, requested_at: ?string, approved_by: ?string, approved_at: ?string, note: ?string}
     */
    public function rnd(object $wo): array
    {
        $topId = (int) ($wo->set_id ?: $wo->id);
        $top = DB::table('prd_work_orders as w')
            ->leftJoin('users as rq', 'rq.id', '=', 'w.rnd_requested_by')
            ->leftJoin('users as ap', 'ap.id', '=', 'w.rnd_approved_by')
            ->where('w.id', $topId)
            ->first(['w.uuid', 'w.number', 'w.rnd_status', 'w.rnd_requested_at', 'w.rnd_approved_at', 'w.rnd_note', 'rq.name as requested_by', 'ap.name as approved_by']);
        $required = DB::table('prd_boms as b')->where('b.requires_rnd_approval', true)
            ->whereIn('b.item_id', fn ($q) => $q->from('prd_work_orders')->select('item_id')
                ->where(fn ($w) => $w->where('id', $topId)->orWhere('set_id', $topId))->where('status', '<>', 'cancelled'))
            ->exists();

        return [
            'required' => $required, 'status' => $top->rnd_status, 'top_uuid' => $top->uuid, 'top_number' => $top->number,
            'is_top' => $topId === (int) $wo->id, 'requested_by' => $top->requested_by, 'requested_at' => $top->rnd_requested_at,
            'approved_by' => $top->approved_by, 'approved_at' => $top->rnd_approved_at, 'note' => $top->rnd_note,
        ];
    }

    /** Parts may be ordered: no R & D approval needed, or approved. */
    public function rndAllowsOrder(object $wo): bool
    {
        $r = $this->rnd($wo);

        return ! $r['required'] || $r['status'] === 'approved';
    }

    public function event(int $woId, string $event, ?int $userId, ?string $note = null, ?string $quantity = null, ?int $stageId = null): void
    {
        DB::table('prd_wo_events')->insert([
            'wo_id' => $woId, 'event' => $event, 'user_id' => $userId, 'note' => $note, 'quantity' => $quantity, 'stage_id' => $stageId,
        ]);
    }

    /** lines with item details, candidates and stock for the WO screen */
    public function lines(object $wo, bool $withPrice): Collection
    {
        $lines = DB::table('prd_wo_lines as l')
            ->join('inv_items as bi', 'bi.id', '=', 'l.bom_item_id')
            ->join('inv_items as i', 'i.id', '=', 'l.item_id')
            ->leftJoin('inv_manufacturers as m', 'm.id', '=', 'i.manufacturer_id')
            ->leftJoin('inv_categories as c', 'c.id', '=', 'i.category_id')
            ->leftJoin('files as fl', 'fl.id', '=', 'i.image_file_id')
            ->where('l.wo_id', $wo->id)
            ->orderBy('l.sort')->orderBy('l.id')
            ->get([
                'l.id', 'l.designators', 'l.quantity_per', 'l.is_optional', 'l.is_skipped', 'l.consumed_quantity', 'l.item_id', 'l.bom_item_id', 'l.bom_line_id',
                'bi.code as bom_code', 'bi.part_number as bom_part_number', 'bi.name as bom_name',
                'i.uuid', 'i.code', 'i.part_number', 'i.name', 'i.unit_code', 'm.name as manufacturer', 'c.name as category',
                'i.cost_price', 'i.cost_currency',
                DB::raw('COALESCE(fl.uuid, inv_default_image_uuid(i.package_id, i.category_id)) AS image_uuid'),
                DB::raw('COALESCE((SELECT sum(quantity) FROM inv_stock_levels sl WHERE sl.item_id = i.id), 0) AS stock'),
            ]);
        $candidates = $this->candidates($lines->pluck('bom_item_id')->map(fn ($v) => (int) $v)->all(), (int) $wo->id);
        $ranks = $this->ranks($lines->pluck('bom_line_id')->filter()->map(fn ($v) => (int) $v)->all());
        $remaining = (float) $wo->quantity - (float) $wo->started_quantity;
        // parts made by a linked sub-assembly WO (e.g. the board)
        $subWos = DB::table('prd_work_orders')->where('parent_wo_id', $wo->id)->where('status', '<>', 'cancelled')
            ->get(['item_id', 'uuid', 'number', 'status', 'quantity', 'completed_quantity'])->groupBy('item_id');

        return $lines->map(function ($l) use ($candidates, $ranks, $remaining, $withPrice, $subWos) {
            $l->sub_wos = ($subWos[$l->item_id] ?? collect())->map(fn ($w) => [
                'uuid' => $w->uuid, 'number' => $w->number, 'status' => $w->status,
                'quantity' => self::plain($w->quantity), 'completed' => self::plain($w->completed_quantity),
            ])->values()->all();
            $l->thumb = $l->image_uuid ? route('inventory.files.show', [$l->image_uuid, 'thumb']) : null;
            $l->required = self::plain((float) $l->quantity_per * $remaining);
            $chosen = collect($candidates[(int) $l->bom_item_id] ?? [])->first(fn ($c) => (int) $c->id === (int) $l->item_id);
            $l->reserved = self::plain($chosen->reserved ?? 0);      // by other work orders
            $l->free = self::plain((float) $l->stock - (float) ($chosen->reserved ?? 0));
            $l->short = ! $l->is_skipped && (float) $l->free < (float) $l->quantity_per * $remaining;
            $l->quantity_per = self::plain($l->quantity_per);
            $l->stock = self::plain($l->stock);
            $l->consumed_quantity = self::plain($l->consumed_quantity);
            $l->cost_price = $withPrice ? self::plain($l->cost_price) : null;
            $l->cost_currency = $withPrice ? $l->cost_currency : null;
            $l->candidates = array_map(fn ($c) => [
                'id' => (int) $c->id, 'code' => $c->code, 'name' => $c->name, 'part_number' => $c->part_number,
                'is_preferred' => (bool) $c->is_preferred, 'is_original' => (bool) $c->is_original, 'stock' => self::plain($c->stock),
                'reserved' => self::plain($c->reserved), 'free' => self::plain($c->free),
                'inactive' => $c->status === 'inactive',
            ], self::ordered($candidates[(int) $l->bom_item_id] ?? [], $ranks[(int) $l->bom_line_id] ?? []));
            unset($l->bom_line_id);
            unset($l->image_uuid);

            return $l;
        });
    }

    public static function plain(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        $s = is_float($value) ? rtrim(rtrim(number_format($value, 4, '.', ''), '0'), '.') : (string) $value;

        return str_contains($s, '.') ? rtrim(rtrim($s, '0'), '.') : $s;
    }
}
