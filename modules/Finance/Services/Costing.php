<?php

declare(strict_types=1);

namespace Modules\Finance\Services;

use Illuminate\Support\Facades\DB;

/**
 * BOM costing. Everything is calculated in INR (rates: INR per 1 unit of a currency),
 * so parts bought in INR, USD and EUR add up correctly; the result is shown in any currency.
 *
 * Price of a BOM line:
 *   1. the part's own price (last purchase / approved / entered),
 *   2. otherwise a substitute's price (marked),
 *   3. a part that is itself an assembly (e.g. a board): its newest saved costing (with its
 *      assembly and extra costs); without one, its components only (marked "no extra costs"),
 *   4. otherwise missing: listed, the costing still adds up the rest.
 */
final class Costing
{
    /** @var array<string, ?float> */
    private array $rates = [];

    public function rate(?string $currency): ?float
    {
        $currency = $currency ?: 'INR';
        if ($currency === 'INR') {
            return 1.0;
        }
        if (! array_key_exists($currency, $this->rates)) {
            $r = DB::table('currency_rates_current')->where('currency_code', $currency)->value('rate');
            $this->rates[$currency] = $r !== null ? (float) $r : null;
        }

        return $this->rates[$currency];
    }

    /** @return array<string, float> rates used (for the snapshot) */
    public function usedRates(): array
    {
        return array_filter($this->rates, fn ($r) => $r !== null);
    }

    public function currentRevision(int $itemId): ?object
    {
        return DB::table('prd_bom_revisions as r')->join('prd_boms as b', 'b.id', '=', 'r.bom_id')
            ->where('b.item_id', $itemId)->where('r.is_current', true)->first(['r.id', 'r.revision']);
    }

    /**
     * @param array{currency: string, assembly_cost: float, price_change_percent: float, extra_costs: list<array{name: string, amount: float}>} $inputs
     */
    public function calculate(int $itemId, ?int $revisionId, array $inputs): array
    {
        $rev = $revisionId
            ? DB::table('prd_bom_revisions as r')->join('prd_boms as b', 'b.id', '=', 'r.bom_id')->where('b.item_id', $itemId)->where('r.id', $revisionId)->first(['r.id', 'r.revision'])
            : null;
        $rev ??= $this->currentRevision($itemId);
        $currency = $inputs['currency'] ?: 'INR';
        $rate = $this->rate($currency);
        $result = $this->components($itemId, $rev ? (int) $rev->id : null, 0, [$itemId]);

        $percent = (float) $inputs['price_change_percent'];
        $buffer = $result['components_inr'] * $percent / 100;
        $extrasTotal = array_sum(array_map(fn ($e) => (float) $e['amount'], $inputs['extra_costs']));
        $addedInr = $rate !== null ? ((float) $inputs['assembly_cost'] + $extrasTotal) * $rate : 0.0;
        $total = $result['components_inr'] + $buffer + $addedInr;
        $warnings = $result['warnings'];
        if ($rate === null) {
            $warnings[] = "No exchange rate for {$currency}: assembly and extra costs are not included. Enter the rate in Currency rates.";
        }

        return [
            'revision_id' => $rev ? (int) $rev->id : null,
            'revision' => $rev?->revision,
            'currency' => $currency,
            'rate' => $rate,
            'lines' => $result['lines'],
            'missing' => $result['missing'],
            'warnings' => array_values(array_unique($warnings)),
            'components_inr' => round($result['components_inr'], 4),
            'buffer_inr' => round($buffer, 4),
            'assembly_inr' => $rate !== null ? round((float) $inputs['assembly_cost'] * $rate, 4) : 0.0,
            'extras_inr' => $rate !== null ? round($extrasTotal * $rate, 4) : 0.0,
            'total_inr' => round($total, 4),
            'total' => $rate ? round($total / $rate, 4) : null,
            'rates' => $this->usedRates(),
        ];
    }

    /**
     * Saves a calculated costing and makes its total the price (production cost) of the item.
     * Used by "Save costing" and by "Recalculate all".
     */
    public function save(object $item, array $inputs, array $r, int $userId, ?string $noteSuffix = null): void
    {
        DB::table('fin_costings')->insert([
            'item_id' => $item->id,
            'bom_revision_id' => $r['revision_id'],
            'revision' => $r['revision'],
            'currency_code' => $inputs['currency'],
            'assembly_cost' => sprintf('%.4F', $inputs['assembly_cost']),
            'price_change_percent' => sprintf('%.2F', $inputs['price_change_percent']),
            'extra_costs' => json_encode($inputs['extra_costs']),
            'components_inr' => sprintf('%.4F', $r['components_inr']),
            'total_inr' => sprintf('%.4F', $r['total_inr']),
            'missing_count' => count($r['missing']),
            'snapshot' => json_encode($r),
            'note' => $inputs['note'],
            'created_by' => $userId,
        ]);
        $this->setPrice((int) $item->id, $r, $userId, $noteSuffix);
    }

    /** The costing result is the price of the board / product (production cost, INR); the selling price stays separate. */
    public function setPrice(int $itemId, array $r, int $userId, ?string $noteSuffix = null): void
    {
        DB::table('inv_items')->where('id', $itemId)->update([
            'cost_price' => sprintf('%.6F', $r['total_inr']),
            'cost_currency' => 'INR',
            'cost_status' => 'costing',
            'cost_note' => 'Production cost from BOM costing, rev ' . $r['revision'] . ', ' . date('d.m.Y')
                . ($r['missing'] ? ' – ' . count($r['missing']) . ' component price(s) missing' : '')
                . ($noteSuffix ? " ({$noteSuffix})" : ''),
            'cost_updated_at' => now(),
            'cost_approved_at' => now(),
            'cost_approved_by' => $userId,
        ]);
    }

    /**
     * Recalculates every product with a current BOM, lowest BOM levels first, so a board is recalculated
     * before the device that uses it. Each product keeps the settings of its last costing (currency,
     * assembly cost, buffer %, extra costs). A new costing is saved only when the result changed.
     *
     * @return array{changed: int, unchanged: int, created: int, skipped: int, missing: int, cycle: list<string>, items: list<array>}
     */
    public function recalculateAll(int $userId, bool $withoutCosting): array
    {
        $products = DB::table('prd_boms as b')->join('inv_items as i', 'i.id', '=', 'b.item_id')
            ->join('prd_bom_revisions as r', fn ($j) => $j->on('r.bom_id', '=', 'b.id')->where('r.is_current', true))
            ->whereNull('i.deleted_at')->where('b.is_eol', false)
            ->get(['i.id', 'i.code', 'i.name', 'i.part_number', 'r.id as revision_id'])->keyBy('id');

        // dependencies: product → products used in its current BOM
        $uses = [];
        $usedBy = [];
        $byRevision = $products->pluck('id', 'revision_id');
        foreach (DB::table('prd_bom_lines')->whereIn('revision_id', $products->pluck('revision_id'))
            ->whereIn('item_id', $products->keys())->get(['revision_id', 'item_id']) as $l) {
            $parent = (int) $byRevision[$l->revision_id];
            $child = (int) $l->item_id;
            if ($parent === $child) {
                continue;
            }
            $uses[$parent][$child] = true;
            $usedBy[$child][$parent] = true;
        }
        // lowest levels first (Kahn); products in a loop go last
        $left = [];
        foreach ($products as $id => $p) {
            $left[$id] = count($uses[$id] ?? []);
        }
        $queue = array_keys(array_filter($left, fn ($n) => $n === 0));
        $order = [];
        while ($queue) {
            $id = array_shift($queue);
            $order[] = $id;
            foreach (array_keys($usedBy[$id] ?? []) as $parent) {
                if (--$left[$parent] === 0) {
                    $queue[] = $parent;
                }
            }
        }
        $cycle = array_values(array_diff($products->keys()->all(), $order));
        $order = [...$order, ...$cycle];

        $last = DB::table('fin_costings as fc')->whereIn('fc.item_id', $products->keys())
            ->select(DB::raw('DISTINCT ON (fc.item_id) fc.item_id, fc.currency_code, fc.assembly_cost, fc.price_change_percent, fc.extra_costs, fc.total_inr, fc.missing_count, fc.bom_revision_id'))
            ->orderBy('fc.item_id')->orderByDesc('fc.id')->get()->keyBy('item_id');

        $out = ['changed' => 0, 'unchanged' => 0, 'created' => 0, 'skipped' => 0, 'missing' => 0, 'cycle' => [], 'items' => []];
        foreach ($cycle as $id) {
            $out['cycle'][] = $products[$id]->part_number ?: $products[$id]->code;
        }
        foreach ($order as $id) {
            $p = $products[$id];
            $prev = $last[$id] ?? null;
            if ($prev === null && ! $withoutCosting) {
                $out['skipped']++;
                continue;
            }
            $inputs = [
                'revision_id' => (int) $p->revision_id,
                'currency' => $prev->currency_code ?? 'INR',
                'assembly_cost' => (float) ($prev->assembly_cost ?? 0),
                'price_change_percent' => (float) ($prev->price_change_percent ?? 0),
                'extra_costs' => $prev ? (json_decode((string) $prev->extra_costs, true) ?: []) : [],
                'note' => 'Recalculate all',
            ];
            $r = $this->calculate((int) $id, (int) $p->revision_id, $inputs);
            if ($r['missing']) {
                $out['missing']++;
            }
            $same = $prev !== null
                && (int) $prev->bom_revision_id === (int) $r['revision_id']
                && abs((float) $prev->total_inr - (float) $r['total_inr']) < 0.00005
                && (int) $prev->missing_count === count($r['missing']);
            if ($same) {
                $out['unchanged']++;
                // the price still follows the costing (it may have been changed by hand in the meantime)
                $cur = DB::table('inv_items')->where('id', $id)->first(['cost_price', 'cost_status']);
                if ($cur->cost_status !== 'costing' || abs((float) $cur->cost_price - (float) $r['total_inr']) >= 0.000001) {
                    $this->setPrice((int) $id, $r, $userId, 'recalculate all');
                }
                continue;
            }
            $this->save($p, $inputs, $r, $userId, 'recalculate all');
            $prev === null ? $out['created']++ : $out['changed']++;
            $out['items'][] = [
                'label' => $p->part_number ?: $p->code,
                'old' => $prev ? (float) $prev->total_inr : null,
                'new' => (float) $r['total_inr'],
            ];
        }

        return $out;
    }

    /**
     * Components of a BOM revision (no assembly / extra costs).
     *
     * @param list<int> $path products above (no endless loops)
     */
    public function components(int $itemId, ?int $revisionId, int $depth, array $path): array
    {
        $lines = [];
        $missing = [];
        $warnings = [];
        $sum = 0.0;
        if ($revisionId === null) {
            return ['lines' => [], 'missing' => [], 'warnings' => ['No BOM revision.'], 'components_inr' => 0.0];
        }

        $rows = DB::table('prd_bom_lines as l')->join('inv_items as i', 'i.id', '=', 'l.item_id')
            ->leftJoin('inv_manufacturers as m', 'm.id', '=', 'i.manufacturer_id')
            ->where('l.revision_id', $revisionId)->orderBy('l.sort')->orderBy('l.id')
            ->get(['l.item_id', 'l.quantity', 'l.designators', 'l.is_optional', 'i.uuid', 'i.code', 'i.part_number', 'i.name', 'i.unit_code',
                'i.cost_price', 'i.cost_currency', 'i.cost_status', 'i.cost_updated_at', 'i.is_assembly', 'm.name as manufacturer']);

        foreach ($rows as $r) {
            $price = $this->linePrice($r, $depth, $path);
            $qty = (float) $r->quantity;
            $lineTotal = $price['unit_inr'] !== null ? $price['unit_inr'] * $qty : null;
            if ($lineTotal !== null) {
                $sum += $lineTotal;
            } else {
                $missing[] = ['uuid' => $r->uuid, 'code' => $r->code, 'part_number' => $r->part_number, 'name' => $r->name, 'reason' => $price['reason']];
            }
            if (! empty($price['warning'])) {
                $warnings[] = $price['warning'];
            }
            $lines[] = [
                'uuid' => $r->uuid, 'code' => $r->code, 'part_number' => $r->part_number, 'name' => $r->name, 'manufacturer' => $r->manufacturer,
                'unit' => $r->unit_code, 'quantity' => $qty, 'designators' => $r->designators, 'is_optional' => (bool) $r->is_optional,
                'source' => $price['source'], 'source_label' => $price['label'], 'status' => $price['status'],
                'price' => $price['price'], 'price_currency' => $price['currency'],
                'unit_inr' => $price['unit_inr'] !== null ? round($price['unit_inr'], 6) : null,
                'total_inr' => $lineTotal !== null ? round($lineTotal, 4) : null,
            ];
        }

        return ['lines' => $lines, 'missing' => $missing, 'warnings' => $warnings, 'components_inr' => $sum];
    }

    /** @return array{unit_inr: ?float, price: ?float, currency: ?string, status: ?string, source: string, label: ?string, reason: ?string, warning?: string} */
    private function linePrice(object $r, int $depth, array $path): array
    {
        // a part that is itself an assembly with a BOM: its costing
        if ($r->is_assembly && ($rev = $this->currentRevision((int) $r->item_id))) {
            $costing = DB::table('fin_costings')->where('item_id', $r->item_id)->orderByDesc('id')->first(['total_inr', 'created_at', 'missing_count', 'revision']);
            if ($costing) {
                return ['unit_inr' => (float) $costing->total_inr, 'price' => (float) $costing->total_inr, 'currency' => 'INR', 'status' => 'costing',
                    'source' => 'costing', 'label' => 'costing ' . date('d/m/Y', strtotime((string) $costing->created_at)) . " (rev {$costing->revision})"
                        . ($costing->missing_count ? ", {$costing->missing_count} prices missing" : ''), 'reason' => null];
            }
            if ($depth < 5 && ! in_array((int) $r->item_id, $path, true)) {
                $sub = $this->components((int) $r->item_id, (int) $rev->id, $depth + 1, [...$path, (int) $r->item_id]);

                return ['unit_inr' => $sub['components_inr'], 'price' => $sub['components_inr'], 'currency' => 'INR', 'status' => 'components',
                    'source' => 'components', 'label' => 'components only' . ($sub['missing'] ? ', ' . count($sub['missing']) . ' prices missing' : ''),
                    'reason' => null,
                    'warning' => ($r->part_number ?: $r->code) . ': no costing yet – its components only, without assembly and extra costs.'];
            }
        }

        if ($r->cost_price !== null) {
            $rate = $this->rate($r->cost_currency);
            if ($rate === null) {
                return ['unit_inr' => null, 'price' => (float) $r->cost_price, 'currency' => $r->cost_currency, 'status' => $r->cost_status,
                    'source' => 'missing', 'label' => null, 'reason' => "no exchange rate for {$r->cost_currency}"];
            }

            return ['unit_inr' => (float) $r->cost_price * $rate, 'price' => (float) $r->cost_price, 'currency' => $r->cost_currency ?: 'INR',
                'status' => $r->cost_status, 'source' => 'own', 'label' => null, 'reason' => null];
        }

        // substitute with a price (preferred first)
        $sub = DB::table('inv_item_substitutes_resolved as s')->join('inv_items as i', 'i.id', '=', 's.substitute_id')
            ->where('s.item_id', $r->item_id)->whereNull('i.deleted_at')->whereNotNull('i.cost_price')
            ->orderByDesc('i.is_preferred')->orderBy('i.code_number')
            ->get(['i.code', 'i.part_number', 'i.cost_price', 'i.cost_currency', 'i.cost_status']);
        foreach ($sub as $s) {
            $rate = $this->rate($s->cost_currency);
            if ($rate !== null) {
                return ['unit_inr' => (float) $s->cost_price * $rate, 'price' => (float) $s->cost_price, 'currency' => $s->cost_currency ?: 'INR',
                    'status' => $s->cost_status, 'source' => 'substitute', 'label' => 'price of substitute ' . ($s->part_number ?: $s->code), 'reason' => null];
            }
        }

        return ['unit_inr' => null, 'price' => null, 'currency' => null, 'status' => null, 'source' => 'missing', 'label' => null, 'reason' => 'no price'];
    }

    /** Unit cost of a product for a calculation: newest costing, otherwise its components now. */
    public function productUnitCost(int $itemId): array
    {
        $c = DB::table('fin_costings')->where('item_id', $itemId)->orderByDesc('id')->first(['uuid', 'total_inr', 'created_at', 'missing_count', 'revision']);
        if ($c) {
            return ['unit_inr' => (float) $c->total_inr, 'source' => 'costing', 'costing_uuid' => $c->uuid, 'date' => $c->created_at,
                'missing' => (int) $c->missing_count, 'revision' => $c->revision];
        }
        $rev = $this->currentRevision($itemId);
        if (! $rev) {
            return ['unit_inr' => null, 'source' => 'none', 'costing_uuid' => null, 'date' => null, 'missing' => 0, 'revision' => null];
        }
        $sub = $this->components($itemId, (int) $rev->id, 0, [$itemId]);

        return ['unit_inr' => $sub['components_inr'], 'source' => 'components', 'costing_uuid' => null, 'date' => null,
            'missing' => count($sub['missing']), 'revision' => $rev->revision];
    }
}
