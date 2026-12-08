<?php

declare(strict_types=1);

namespace Modules\Production\Services;

use Illuminate\Support\Facades\DB;

/**
 * Work orders given to Aster Data (GET /api/v1/work-orders/active).
 *
 * Rules:
 *  - only products whose BOM has "Aster Data send enable" ticked;
 *  - only work orders that are started and not finished (status in_production);
 *  - linked WOs (product + sub-assemblies): only the top (main) WO is sent, as one entry. The sub-assembly WOs
 *    are never sent alone; a sub-assembly is listed inside the main entry only if its BOM also has the box ticked.
 *    The set counts as started as soon as the main WO or one of those sub-assembly WOs is in production
 *    (the board is often made first).
 *  - a ticked sub-assembly whose main product is not ticked is sent on its own, like a single WO.
 */
final class AsterWorkOrders
{
    /** @return list<array<string, mixed>> */
    public function active(): array
    {
        $rows = DB::table('prd_work_orders as w')
            ->join('inv_items as i', 'i.id', '=', 'w.item_id')
            ->leftJoin('prd_boms as b', 'b.item_id', '=', 'w.item_id')
            ->leftJoin('prd_work_orders as t', 't.id', '=', 'w.set_id')
            ->leftJoin('prd_boms as tb', 'tb.item_id', '=', 't.item_id')
            ->whereNotIn('w.status', ['done', 'cancelled'])
            ->where('b.aster_send', true)
            ->orderBy('w.id')
            ->get(['w.id', 'w.number', 'w.status', 'w.quantity', 'w.started_quantity', 'w.completed_quantity', 'w.due_date', 'w.priority',
                'w.started_at', 'w.set_id', 'w.parent_wo_id', 'w.serials_skipped',
                'i.code', 'i.part_number', 'i.name', 'i.serial_tracking', 'i.serial_source', 'i.serial_prefix', 'i.serial_digits',
                DB::raw('COALESCE(tb.aster_send, false) AS top_sends'), 't.status as top_status']);

        $entries = [];   // key: id of the WO the entry is about
        $subs = [];      // top WO id => list of sub-assembly WOs
        foreach ($rows as $r) {
            $isSub = $r->set_id !== null && (int) $r->set_id !== (int) $r->id;
            if ($isSub && $r->top_sends && ! in_array($r->top_status, ['done', 'cancelled'], true)) {
                $subs[(int) $r->set_id][] = $r;      // goes inside the main WO
            } else {
                $entries[(int) $r->id] = $r;
            }
        }

        $counts = DB::table('prd_serials')->whereIn('wo_id', $rows->pluck('id'))->groupBy('wo_id')
            ->selectRaw('wo_id, count(*) AS n')->get()->mapWithKeys(fn ($c) => [(int) $c->wo_id => (int) $c->n]);

        $out = [];
        foreach ($entries as $id => $r) {
            $children = $subs[$id] ?? [];
            $started = $r->status === 'in_production'
                || collect($children)->contains(fn ($c) => $c->status === 'in_production');
            if (! $started) {
                continue;
            }
            $out[] = $this->wo($r, $counts) + [
                'sub_assemblies' => array_map(fn ($c) => $this->wo($c, $counts) + ['parent_work_order' => $this->number($c->parent_wo_id)], $children),
            ];
        }

        return $out;
    }

    /**
     * For the badge on the WO page: null = product not sent to Aster Data;
     * otherwise whether the WO is in the list now and, for a sub-assembly, under which main WO.
     *
     * @return array{active: bool, main: ?string}|null
     */
    public function badge(int $woId, string $number): ?array
    {
        $sends = DB::table('prd_work_orders as w')->join('prd_boms as b', 'b.item_id', '=', 'w.item_id')
            ->where('w.id', $woId)->value('b.aster_send');
        if (! $sends) {
            return null;
        }
        foreach ($this->active() as $e) {
            if ($e['number'] === $number) {
                return ['active' => true, 'main' => null];
            }
            foreach ($e['sub_assemblies'] as $sub) {
                if ($sub['number'] === $number) {
                    return ['active' => true, 'main' => $e['number']];
                }
            }
        }

        return ['active' => false, 'main' => null];
    }

    /**
     * Open work orders that are NOT given to Aster Data now, with the reason (for the Aster Data log page).
     *
     * @param list<array<string, mixed>> $active result of active()
     * @return list<array<string, mixed>>
     */
    public function notSent(array $active): array
    {
        $sent = [];
        foreach ($active as $e) {
            $sent[$e['number']] = true;
            foreach ($e['sub_assemblies'] as $sub) {
                $sent[$sub['number']] = true;
            }
        }
        $rows = DB::table('prd_work_orders as w')
            ->join('inv_items as i', 'i.id', '=', 'w.item_id')
            ->leftJoin('prd_boms as b', 'b.item_id', '=', 'w.item_id')
            ->leftJoin('prd_work_orders as t', 't.id', '=', 'w.set_id')
            ->leftJoin('prd_boms as tb', 'tb.item_id', '=', 't.item_id')
            ->whereIn('w.status', ['draft', 'parts_ordered', 'in_production'])
            ->orderByDesc('w.id')->limit(300)
            ->get(['w.uuid', 'w.id', 'w.number', 'w.status', 'w.set_id', 'i.part_number', 'i.name', 'i.uuid as item_uuid',
                DB::raw('COALESCE(b.aster_send, false) AS sends'), DB::raw('COALESCE(tb.aster_send, false) AS top_sends'), 't.number as top_number']);

        $out = [];
        foreach ($rows as $r) {
            if (isset($sent[$r->number])) {
                continue;
            }
            $isSub = $r->set_id !== null && (int) $r->set_id !== (int) $r->id;
            if (! $r->sends) {
                if ($r->status !== 'in_production') {
                    continue;   // not started and not ticked: nothing to explain
                }
                $reason = $isSub && $r->top_sends
                    ? "Sub-assembly of {$r->top_number}: its BOM has \"Aster Data send enable\" off, so it is not listed inside the main WO."
                    : 'BOM of this product has "Aster Data send enable" off.';
            } elseif ($isSub && $r->top_sends) {
                $reason = "Sent inside the main WO {$r->top_number} once that set is started.";
            } else {
                $reason = 'Not started yet (status ' . $r->status . '). It is sent when production starts.';
            }
            $out[] = ['uuid' => $r->uuid, 'number' => $r->number, 'status' => $r->status, 'part_number' => $r->part_number,
                'name' => $r->name, 'item_uuid' => $r->item_uuid, 'enabled' => (bool) $r->sends, 'reason' => $reason];
        }

        return $out;
    }

    private function number(?int $id): ?string
    {
        return $id ? DB::table('prd_work_orders')->where('id', $id)->value('number') : null;
    }

    /** @param \Illuminate\Support\Collection<int,int> $counts */
    private function wo(object $r, $counts): array
    {
        return [
            'number' => $r->number,
            'status' => $r->status,
            'quantity' => (float) $r->quantity,
            'started_quantity' => (float) $r->started_quantity,
            'completed_quantity' => (float) $r->completed_quantity,
            'due_date' => $r->due_date,
            'priority' => (int) $r->priority,
            'started_at' => $r->started_at ? date(DATE_ATOM, strtotime((string) $r->started_at)) : null,
            'serials_skipped' => (bool) $r->serials_skipped,
            'serials_count' => $counts[(int) $r->id] ?? 0,
            'product' => [
                'code' => $r->code, 'part_number' => $r->part_number, 'name' => $r->name,
                'serial_tracking' => (bool) $r->serial_tracking, 'serial_source' => $r->serial_source,
                'serial_prefix' => $r->serial_prefix, 'serial_digits' => $r->serial_digits !== null ? (int) $r->serial_digits : null,
            ],
        ];
    }
}
