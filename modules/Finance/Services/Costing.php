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
