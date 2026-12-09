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

/** BOM costing of products: component prices (any currency → INR) + assembly + buffer % + extra costs per unit. */
final class CostingController extends Controller
{
    use HandlesDatabaseWrites;

    public function __construct(private readonly Costing $costing)
    {
    }

    public function index(Request $request): Response
    {
        $f = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'without' => ['nullable', 'string', 'max:5'],
            'currency' => ['nullable', Rule::exists('currencies', 'code')],
        ]);
        $currency = $f['currency'] ?? $request->session()->get('finance.currency', 'INR');
        $request->session()->put('finance.currency', $currency);

        $query = DB::table('prd_boms as b')->join('inv_items as i', 'i.id', '=', 'b.item_id')
            ->join('prd_bom_revisions as r', fn ($j) => $j->on('r.bom_id', '=', 'b.id')->where('r.is_current', true))
            ->leftJoin('inv_categories as c', 'c.id', '=', 'i.category_id')
            ->leftJoin('files as fl', 'fl.id', '=', 'i.image_file_id')
            ->leftJoinLateral(DB::table('fin_costings as fc')->whereColumn('fc.item_id', 'i.id')->orderByDesc('fc.id')->limit(1)
                ->select(['fc.uuid', 'fc.total_inr', 'fc.currency_code', 'fc.created_at', 'fc.missing_count', 'fc.revision']), 'lc')
            ->whereNull('i.deleted_at');
        if (! $request->boolean('without')) {
            $query->where('b.is_eol', false);
        }
        if ($request->boolean('without')) {
            $query->whereNull('lc.uuid');
        }
        $words = preg_split('/\s+/u', trim((string) ($f['q'] ?? '')), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if ($words !== []) {
            $query->whereIn('i.id', function ($sub) use ($words): void {
                $sub->select('item_id')->from('inv_item_search');
                foreach (array_slice($words, 0, 6) as $word) {
                    $sub->whereRaw('search_text LIKE erp_search_normalize(?)', ['%' . addcslashes(mb_strtolower($word), '%_\\') . '%']);
                }
            });
        }

        return Inertia::render('finance/Costings', [
            'filters' => ['q' => $f['q'] ?? '', 'without' => $request->boolean('without'), 'currency' => $currency],
            'rows' => $query->orderBy('c.path')->orderBy('i.name')->limit(500)
                ->get(['i.uuid', 'i.code', 'i.name', 'i.part_number', 'c.name as category', 'r.revision as current_revision',
                    'lc.uuid as costing_uuid', 'lc.total_inr', 'lc.created_at as costing_at', 'lc.missing_count', 'lc.revision as costing_revision',
                    DB::raw('COALESCE(fl.uuid, inv_default_image_uuid(i.package_id, i.category_id)) AS image_uuid')])
                ->map(function ($r) {
                    $r->thumb = $r->image_uuid ? route('inventory.files.show', [$r->image_uuid, 'thumb']) : null;
                    unset($r->image_uuid);

                    return $r;
                }),
            'currencies' => self::currencies(),
            'rates' => PriceController::rates(),
            'canRecalculate' => $request->user()->can('finance.costing.manage'),
            'counts' => [
                'unverified' => DB::table('inv_items')->whereNull('deleted_at')->where('cost_status', 'unverified')->count(),
            ],
        ]);
    }

    public function show(Request $request, string $uuid): Response
    {
        $item = $this->product($uuid);
        $costings = DB::table('fin_costings as fc')->leftJoin('users as u', 'u.id', '=', 'fc.created_by')
            ->where('fc.item_id', $item->id)->orderByDesc('fc.id')->limit(100)
            ->get(['fc.uuid', 'fc.revision', 'fc.currency_code', 'fc.assembly_cost', 'fc.price_change_percent', 'fc.extra_costs', 'fc.components_inr',
                'fc.total_inr', 'fc.missing_count', 'fc.note', 'fc.created_at', 'u.name as user'])
            ->map(function ($c) {
                $c->extra_costs = json_decode((string) $c->extra_costs, true) ?: [];
                foreach (['assembly_cost', 'price_change_percent', 'components_inr', 'total_inr'] as $k) {
                    $c->{$k} = PriceController::plain($c->{$k});
                }

                return $c;
            });

        $latest = $costings->first();
        $defaults = [
            'currency' => $latest->currency_code ?? $request->session()->get('finance.currency', 'INR'),
            'assembly_cost' => $latest->assembly_cost ?? '0',
            'price_change_percent' => $latest->price_change_percent ?? '0',
            'extra_costs' => $latest->extra_costs ?? [['name' => 'Transport', 'amount' => '0'], ['name' => 'Duty', 'amount' => '0']],
            'note' => '',
        ];

        return Inertia::render('finance/CostingShow', [
            'item' => $item,
            'revisions' => DB::table('prd_bom_revisions as r')->join('prd_boms as b', 'b.id', '=', 'r.bom_id')->where('b.item_id', $item->id)
                ->orderByDesc('r.is_current')->orderByDesc('r.id')->get(['r.id', 'r.revision', 'r.is_current']),
            'defaults' => $defaults,
            'costings' => $costings,
            'currencies' => self::currencies(),
            'rates' => PriceController::rates(),
            'can' => [
                'save' => $request->user()->can('finance.costing.manage'),
                'prices' => $request->user()->can('finance.price.manage'),
            ],
        ]);
    }

    /** Live calculation (not saved). */
    public function calculate(Request $request, string $uuid): JsonResponse
    {
        $item = $this->product($uuid);
        $inputs = $this->inputs($request);

        return response()->json($this->costing->calculate((int) $item->id, $inputs['revision_id'], $inputs));
    }

    public function store(Request $request, string $uuid): RedirectResponse
    {
        $item = $this->product($uuid);
        $inputs = $this->inputs($request);
        $r = $this->costing->calculate((int) $item->id, $inputs['revision_id'], $inputs);
        abort_if($r['revision_id'] === null, 422, 'The product has no BOM.');

        // the result becomes the price (production cost) of the item – see Costing::save
        $this->guardWrite(function () use ($item, $inputs, $r, $request): void {
            $this->costing->save($item, $inputs, $r, (int) $request->user()->id);
        });

        return back()->with('success', 'Costing saved. ' . number_format((float) $r['total_inr'], 2, '.', ',') . ' INR is now the price (production cost) of ' . ($item->part_number ?: $item->code) . '.'
            . ($r['missing'] ? ' ' . count($r['missing']) . ' component price(s) are missing.' : ''));
    }

    /** Recalculates all products with a BOM, lowest levels first; each result becomes the item's price. */
    public function recalculateAll(Request $request): RedirectResponse
    {
        $withoutCosting = $request->boolean('without_costing');
        @set_time_limit(600);
        $out = null;
        $this->guardWrite(function () use (&$out, $request, $withoutCosting): void {
            $out = $this->costing->recalculateAll((int) $request->user()->id, $withoutCosting);
        });

        $msg = 'Recalculated: ' . $out['changed'] . ' price(s) changed, ' . $out['unchanged'] . ' unchanged'
            . ($out['created'] ? ', ' . $out['created'] . ' new costing(s)' : '')
            . ($out['skipped'] ? ', ' . $out['skipped'] . ' product(s) without a costing skipped' : '') . '.'
            . ($out['missing'] ? ' ' . $out['missing'] . ' product(s) have missing component prices.' : '')
            . ($out['cycle'] ? ' BOM loop (calculated last, check the BOMs): ' . implode(', ', array_slice($out['cycle'], 0, 10)) . '.' : '');
        $changes = array_map(fn ($i) => $i['label'] . ': ' . ($i['old'] === null ? '–' : number_format($i['old'], 2, '.', ',')) . ' → ' . number_format($i['new'], 2, '.', ',') . ' INR', array_slice($out['items'], 0, 15));
        if ($changes) {
            $msg .= ' Changes: ' . implode('; ', $changes) . (count($out['items']) > 15 ? '; … and ' . (count($out['items']) - 15) . ' more.' : '.');
        }

        return back()->with('success', $msg);
    }

    /** A saved costing with its lines as they were. */
    public function snapshot(string $costingUuid): JsonResponse
    {
        $c = DB::table('fin_costings')->where('uuid', $costingUuid)->first(['snapshot']);
        abort_if($c === null, 404);

        return response()->json(json_decode((string) $c->snapshot, true));
    }

    public function export(string $costingUuid): BinaryFileResponse
    {
        $c = DB::table('fin_costings as fc')->join('inv_items as i', 'i.id', '=', 'fc.item_id')->leftJoin('users as u', 'u.id', '=', 'fc.created_by')
            ->where('fc.uuid', $costingUuid)->first(['fc.*', 'i.code', 'i.name', 'i.part_number', 'u.name as user']);
        abort_if($c === null, 404);
        $s = json_decode((string) $c->snapshot, true);
        $cur = $c->currency_code;
        $rate = (float) ($s['rate'] ?? 0) ?: 1.0;
        $conv = fn ($inr) => $inr === null ? null : round((float) $inr / $rate, 4);
        $company = Settings::company();

        $x = new SimpleXlsx('Costing', [5, 22, 40, 18, 9, 14, 8, 16, 16, 28]);
        $x->row([$company['name'] ?: 'Costing'], 'muted');
        $x->row(["BOM costing – {$c->name}"], 'title', 26);
        $x->merge('A2:J2');
        $x->row([]);
        $lv = ['default', 'label', 'value', 'default', 'default', 'label', 'value', 'value'];
        $x->row(['', 'Product', $c->name, '', '', 'Date', date('d/m/Y H:i', strtotime((string) $c->created_at))], $lv);
        $x->row(['', 'Part number', (string) $c->part_number, '', '', 'By', (string) $c->user], $lv);
        $x->row(['', 'ARAD code', $c->code, '', '', 'BOM revision', (string) $c->revision], $lv);
        $rates = [];
        foreach ($s['rates'] ?? [] as $code => $r) {
            $rates[] = "1 {$code} = {$r} INR";
        }
        $x->row(['', 'Currency', $cur, '', '', 'Rates', $rates ? implode(', ', $rates) : '–'], $lv);
        $x->row([]);
        $x->header(['#', 'Part number', 'Description', 'Manufacturer', 'Qty', 'Unit price', 'Cur.', "Unit price {$cur}", "Total {$cur}", 'Note']);
        foreach ($s['lines'] ?? [] as $n => $l) {
            $grey = $l['status'] === 'unverified';
            $note = match ($l['source']) {
                'substitute', 'costing', 'components' => (string) $l['source_label'],
                'missing' => 'PRICE MISSING',
                default => $grey ? 'price not approved' : '',
            };
            $x->row([$n + 1, (string) ($l['part_number'] ?: '—'), $l['name'], (string) $l['manufacturer'], (float) $l['quantity'],
                $l['price'], (string) $l['price_currency'], $conv($l['unit_inr']), $conv($l['total_inr']), $note],
                ['num', 'cell', 'cell', 'cell', 'num', $grey ? 'money_grey' : 'money', 'cell', $grey ? 'money_grey' : 'money', $grey ? 'money_grey' : 'money', $grey ? 'cell_grey' : 'cell']);
        }
        $x->row([]);
        $sum = fn (string $label, $inr, string $style = 'money') => $x->row(['', '', '', '', '', '', '', $label, $conv($inr)],
            ['default', 'default', 'default', 'default', 'default', 'default', 'default', $style === 'money_total' ? 'label_total' : 'cell', $style]);
        $sum('Components', $s['components_inr']);
        if ((float) $c->price_change_percent != 0.0) {
            $sum('Buffer ' . PriceController::plain($c->price_change_percent) . ' %', $s['buffer_inr']);
        }
        $sum('Assembly', $s['assembly_inr']);
        foreach (json_decode((string) $c->extra_costs, true) ?: [] as $e) {
            $sum((string) $e['name'], (float) $e['amount'] * $rate);
        }
        $sum('Total per unit', $s['total_inr'], 'money_total');
        if ($cur !== 'INR') {
            $x->row(['', '', '', '', '', '', '', '= INR', round((float) $s['total_inr'], 2)], ['default', 'default', 'default', 'default', 'default', 'default', 'default', 'cell', 'money']);
        }
        $x->row([]);
        if (! empty($s['missing'])) {
            $x->row(['', 'Missing prices (' . count($s['missing']) . '):'], ['default', 'label']);
            foreach ($s['missing'] as $m) {
                $x->row(['', (string) ($m['part_number'] ?: $m['code']), $m['name'] . ' – ' . $m['reason']], 'muted');
            }
        }
        foreach ($s['warnings'] ?? [] as $w) {
            $x->row(['', $w], 'muted');
        }
        if ($c->note) {
            $x->row(['', 'Note: ' . $c->note], 'muted');
        }
        $x->row(['', 'Grey = price not approved yet.'], 'muted');

        $tmp = tempnam(sys_get_temp_dir(), 'cost') . '.xlsx';
        $x->save($tmp);
        $name = preg_replace('/[^A-Za-z0-9._-]+/', '_', ($c->part_number ?: $c->code) . '_costing_' . date('Y-m-d', strtotime((string) $c->created_at)));

        return response()->download($tmp, $name . '.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ])->deleteFileAfterSend();
    }

    // ------------------------------------------------------------------

    private function product(string $uuid): object
    {
        $item = DB::table('inv_items as i')->leftJoin('files as fl', 'fl.id', '=', 'i.image_file_id')
            ->where('i.uuid', $uuid)->whereNull('i.deleted_at')
            ->first(['i.id', 'i.uuid', 'i.code', 'i.name', 'i.part_number', 'i.unit_code',
                DB::raw('COALESCE(fl.uuid, inv_default_image_uuid(i.package_id, i.category_id)) AS image_uuid')]);
        abort_if($item === null, 404);
        $item->thumb = $item->image_uuid ? route('inventory.files.show', [$item->image_uuid, 'thumb']) : null;
        unset($item->image_uuid);

        return $item;
    }

    private function inputs(Request $request): array
    {
        $d = $request->validate([
            'revision_id' => ['nullable', 'integer'],
            'currency' => ['required', Rule::exists('currencies', 'code')],
            'assembly_cost' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            'price_change_percent' => ['nullable', 'numeric', 'min:-100', 'max:1000'],
            'extra_costs' => ['nullable', 'array', 'max:20'],
            'extra_costs.*.name' => ['nullable', 'string', 'max:60'],
            'extra_costs.*.amount' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            'note' => ['nullable', 'string', 'max:1000'],
        ]);
        $extras = [];
        foreach ($d['extra_costs'] ?? [] as $e) {
            $name = trim((string) ($e['name'] ?? ''));
            $amount = (float) ($e['amount'] ?? 0);
            if ($name !== '' || $amount > 0) {
                $extras[] = ['name' => $name !== '' ? $name : 'Additional cost', 'amount' => $amount];
            }
        }

        return [
            'revision_id' => isset($d['revision_id']) ? (int) $d['revision_id'] : null,
            'currency' => $d['currency'],
            'assembly_cost' => (float) ($d['assembly_cost'] ?? 0),
            'price_change_percent' => (float) ($d['price_change_percent'] ?? 0),
            'extra_costs' => $extras,
            'note' => trim((string) ($d['note'] ?? '')) ?: null,
        ];
    }

    public static function currencies(): array
    {
        return DB::table('currencies')->where('is_active', true)->orderBy('sort')->pluck('code')->all();
    }
}
