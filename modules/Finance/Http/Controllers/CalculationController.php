<?php

declare(strict_types=1);

namespace Modules\Finance\Http\Controllers;

use App\Core\Http\Concerns\HandlesDatabaseWrites;
use App\Core\Support\Settings;
use App\Core\Support\SimpleXlsx;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Finance\Services\Costing;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Production calculation: several products × quantity. Unit cost = the product's newest costing
 * (otherwise its components now, marked). Only a calculator – it creates nothing in production.
 */
final class CalculationController extends Controller
{
    use HandlesDatabaseWrites;

    public function __construct(private readonly Costing $costing)
    {
    }

    public function index(Request $request): Response
    {
        return Inertia::render('finance/Calculations', [
            'calculations' => DB::table('fin_calculations as c')->leftJoin('users as u', 'u.id', '=', 'c.created_by')
                ->orderByDesc('c.updated_at')->limit(300)
                ->get(['c.uuid', 'c.name', 'c.currency_code', 'c.lines', 'c.note', 'c.created_at', 'c.updated_at', 'u.name as user'])
                ->map(function ($c) {
                    $c->products = count(json_decode((string) $c->lines, true) ?: []);
                    unset($c->lines);

                    return $c;
                }),
            'canEdit' => $request->user()->can('finance.costing.manage'),
        ]);
    }

    public function create(Request $request): Response
    {
        return $this->editor($request, null);
    }

    public function show(Request $request, string $uuid): Response
    {
        $c = DB::table('fin_calculations')->where('uuid', $uuid)->first();
        abort_if($c === null, 404);

        return $this->editor($request, $c);
    }

    /** Unit costs of the products (JSON, for the editor). */
    public function evaluate(Request $request): JsonResponse
    {
        $d = $request->validate(['items' => ['required', 'array', 'max:100'], 'items.*' => ['uuid']]);
        $out = [];
        foreach (DB::table('inv_items')->whereIn('uuid', $d['items'])->get(['id', 'uuid']) as $i) {
            $out[$i->uuid] = $this->costing->productUnitCost((int) $i->id);
        }

        return response()->json(['costs' => $out, 'rates' => PriceController::rates()]);
    }

    public function lookup(Request $request): JsonResponse
    {
        $q = trim((string) $request->query('q', ''));
        $query = DB::table('inv_items as i')->join('prd_boms as b', 'b.item_id', '=', 'i.id')->whereNull('i.deleted_at');
        $words = preg_split('/\s+/u', $q, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if ($words !== []) {
            $query->whereIn('i.id', function ($sub) use ($words): void {
                $sub->select('item_id')->from('inv_item_search');
                foreach (array_slice($words, 0, 6) as $word) {
                    $sub->whereRaw('search_text LIKE erp_search_normalize(?)', ['%' . addcslashes(mb_strtolower($word), '%_\\') . '%']);
                }
            });
        }

        return response()->json(['items' => $query->orderBy('b.is_eol')->orderBy('i.name')->limit(20)
            ->get(['i.uuid', 'i.code', 'i.name', 'i.part_number', 'i.unit_code', 'b.is_eol'])]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validated($request);
        $uuid = $this->guardWrite(fn () => DB::table('fin_calculations')->insertGetId($data + ['created_by' => $request->user()->id], 'uuid'));

        return redirect()->route('finance.calculations.show', $uuid)->with('success', 'Calculation saved.');
    }

    public function update(Request $request, string $uuid): RedirectResponse
    {
        $c = DB::table('fin_calculations')->where('uuid', $uuid)->first(['id']);
        abort_if($c === null, 404);
        $version = (int) $request->validate(['version' => ['required', 'integer']])['version'];
        $data = $this->validated($request);
        $this->guardWrite(fn () => $this->updateVersioned('fin_calculations', (int) $c->id, $version, $data + ['updated_at' => now()]));

        return back()->with('success', 'Calculation saved.');
    }

    public function destroy(string $uuid): RedirectResponse
    {
        $this->guardWrite(fn () => DB::table('fin_calculations')->where('uuid', $uuid)->delete());

        return redirect()->route('finance.calculations.index')->with('success', 'Calculation deleted.');
    }

    public function export(string $uuid): BinaryFileResponse
    {
        $c = DB::table('fin_calculations as c')->leftJoin('users as u', 'u.id', '=', 'c.created_by')->where('c.uuid', $uuid)->first(['c.*', 'u.name as user']);
        abort_if($c === null, 404);
        $cur = $c->currency_code;
        $rate = $this->costing->rate($cur) ?: 1.0;
        $lines = $this->lines(json_decode((string) $c->lines, true) ?: []);
        $company = Settings::company();

        $x = new SimpleXlsx('Calculation', [5, 22, 40, 12, 8, 18, 18, 34]);
        $x->row([$company['name'] ?: 'Calculation'], 'muted');
        $x->row(["Production calculation – {$c->name}"], 'title', 26);
        $x->merge('A2:H2');
        $x->row([]);
        $x->row(['', 'Date', date('d/m/Y'), '', '', 'Currency', $cur . ($cur !== 'INR' ? " (1 {$cur} = {$rate} INR)" : '')],
            ['default', 'label', 'value', 'default', 'default', 'label', 'value']);
        $x->row([]);
        $x->header(['#', 'Part number', 'Product', 'Quantity', 'Unit', "Unit cost {$cur}", "Total {$cur}", 'Based on']);
        $sum = 0.0;
        foreach ($lines as $n => $l) {
            $unit = $l['cost']['unit_inr'] !== null ? $l['cost']['unit_inr'] / $rate : null;
            $total = $unit !== null ? $unit * $l['quantity'] : null;
            $sum += $total ?? 0;
            $basis = match ($l['cost']['source']) {
                'costing' => 'costing ' . date('d/m/Y', strtotime((string) $l['cost']['date'])) . " (rev {$l['cost']['revision']})",
                'components' => 'components only (no costing yet)',
                default => 'NO BOM / NO COST',
            } . ($l['cost']['missing'] ? ", {$l['cost']['missing']} prices missing" : '');
            $x->row([$n + 1, (string) ($l['part_number'] ?: '—'), $l['name'], $l['quantity'], (string) $l['unit_code'], $unit, $total, $basis],
                ['num', 'cell', 'cell', 'num', 'cell', 'money', 'money', 'cell']);
        }
        $x->row([]);
        $x->row(['', '', '', '', '', 'Total', round($sum, 4)], ['default', 'default', 'default', 'default', 'default', 'label_total', 'money_total']);
        if ($c->note) {
            $x->row([]);
            $x->row(['', 'Note: ' . $c->note], 'muted');
        }

        $tmp = tempnam(sys_get_temp_dir(), 'calc') . '.xlsx';
        $x->save($tmp);

        return response()->download($tmp, preg_replace('/[^A-Za-z0-9._-]+/', '_', 'calculation_' . $c->name) . '.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ])->deleteFileAfterSend();
    }

    // ------------------------------------------------------------------

    private function editor(Request $request, ?object $c): Response
    {
        $raw = $c ? (json_decode((string) $c->lines, true) ?: []) : [];

        return Inertia::render('finance/CalculationForm', [
            'calculation' => $c ? ['uuid' => $c->uuid, 'name' => $c->name, 'currency_code' => $c->currency_code, 'note' => $c->note, 'version' => $c->version] : null,
            'lines' => array_map(fn ($l) => [
                'uuid' => $l['uuid'], 'code' => $l['code'], 'name' => $l['name'], 'part_number' => $l['part_number'], 'unit_code' => $l['unit_code'],
                'quantity' => $l['quantity'], 'cost' => $l['cost'],
            ], $this->lines($raw)),
            'currencies' => CostingController::currencies(),
            'rates' => PriceController::rates(),
            'defaultCurrency' => $request->session()->get('finance.currency', 'INR'),
            'canEdit' => $request->user()->can('finance.costing.manage'),
        ]);
    }

    /** @param list<array{item_id: int, quantity: float}> $raw */
    private function lines(array $raw): array
    {
        $items = DB::table('inv_items')->whereIn('id', array_column($raw, 'item_id'))->get(['id', 'uuid', 'code', 'name', 'part_number', 'unit_code'])->keyBy('id');
        $out = [];
        foreach ($raw as $l) {
            $i = $items[$l['item_id']] ?? null;
            if ($i === null) {
                continue;
            }
            $out[] = ['uuid' => $i->uuid, 'code' => $i->code, 'name' => $i->name, 'part_number' => $i->part_number, 'unit_code' => $i->unit_code,
                'quantity' => (float) $l['quantity'], 'cost' => $this->costing->productUnitCost((int) $i->id)];
        }

        return $out;
    }

    private function validated(Request $request): array
    {
        $d = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'currency_code' => ['required', Rule::exists('currencies', 'code')],
            'note' => ['nullable', 'string', 'max:2000'],
            'lines' => ['array', 'max:100'],
            'lines.*.uuid' => ['required', 'uuid'],
            'lines.*.quantity' => ['required', 'numeric', 'gt:0', 'max:99999999'],
        ]);
        $ids = DB::table('inv_items')->whereIn('uuid', array_column($d['lines'] ?? [], 'uuid'))->pluck('id', 'uuid');
        $lines = [];
        foreach ($d['lines'] ?? [] as $l) {
            if (isset($ids[$l['uuid']])) {
                $lines[] = ['item_id' => (int) $ids[$l['uuid']], 'quantity' => (float) $l['quantity']];
            }
        }

        return ['name' => trim($d['name']), 'currency_code' => $d['currency_code'], 'note' => trim((string) ($d['note'] ?? '')) ?: null, 'lines' => json_encode($lines)];
    }
}
