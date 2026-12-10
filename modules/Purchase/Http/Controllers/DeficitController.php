<?php

declare(strict_types=1);

namespace Modules\Purchase\Http\Controllers;

use App\Core\Http\Concerns\HandlesDatabaseWrites;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Purchase\Services\Demand;
use Modules\Purchase\Services\RfqService;
use Modules\Purchase\Support\Num;

/**
 * Production deficit: items where demand (open purchase requests, later work
 * orders) + minimum stock is more than the stock. Shortage = what still has to
 * be ordered after the open purchase orders.
 */
final class DeficitController extends Controller
{
    use HandlesDatabaseWrites;

    private const PAGE = 100;

    public function index(Request $request): Response|\Illuminate\Http\RedirectResponse
    {
        if (! $request->user()->can('purchase.list.view')) {
            abort_unless($request->user()->can('purchase.request.create'), 403);

            return redirect()->route('purchase.requests.index');   // may only make purchase requests
        }

        return Inertia::render('purchase/Deficit', [
            'manufacturers' => DB::table('inv_manufacturers')->where('is_active', true)->orderBy('name')->get(['id', 'name']),
            'categories' => DB::table('inv_categories as c')->join('inv_sections as s', 's.id', '=', 'c.section_id')
                ->whereNull('c.deleted_at')->orderBy('s.sort')->orderBy('c.path')
                ->get(['c.id', 'c.name', 'c.depth', 's.name as section']),
        ]);
    }

    public function search(Request $request): JsonResponse
    {
        $f = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'category' => ['nullable', 'integer'],
            'manufacturer' => ['nullable', 'integer'],
            'rfq' => ['nullable', Rule::in(['', 'none', 'yes'])],
            'ordered' => ['nullable', Rule::in(['', 'no', 'yes'])],
            'source' => ['nullable', Rule::in(['', 'request', 'min_stock', 'work_order'])],
            'offset' => ['nullable', 'integer', 'min:0'],
        ]);

        Demand::closeSatisfiedMinStock();
        $openRfq = "SELECT count(DISTINCT r.supplier_id) FROM pur_rfq_lines rl JOIN pur_rfqs r ON r.id = rl.rfq_id
                     WHERE rl.item_id = d.item_id AND r.status IN ('draft', 'sent', 'quoted')";

        $query = DB::table('pur_deficit as d')
            ->join('inv_items as i', 'i.id', '=', 'd.item_id')
            ->join('inv_categories as c', 'c.id', '=', 'i.category_id')
            ->leftJoin('inv_manufacturers as m', 'm.id', '=', 'i.manufacturer_id')
            ->leftJoin('files as fl', 'fl.id', '=', 'i.image_file_id');

        $words = preg_split('/\s+/u', trim((string) ($f['q'] ?? '')), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if ($words !== []) {
            $query->whereIn('i.id', function ($sub) use ($words): void {
                $sub->select('item_id')->from('inv_item_search');
                foreach (array_slice($words, 0, 6) as $word) {
                    $sub->whereRaw('search_text LIKE erp_search_normalize(?)', ['%' . addcslashes(mb_strtolower($word), '%_\\') . '%']);
                }
            });
        }
        if (! empty($f['category'])) {
            $query->whereRaw('c.path <@ (SELECT path FROM inv_categories WHERE id = ?)', [$f['category']]);
        }
        if (! empty($f['manufacturer'])) {
            $query->where('i.manufacturer_id', $f['manufacturer']);
        }
        if (($f['rfq'] ?? '') !== '') {
            $query->whereRaw("({$openRfq}) " . ($f['rfq'] === 'yes' ? '> 0' : '= 0'));
        }
        if (($f['source'] ?? '') !== '') {
            $query->whereExists(fn ($x) => $x->from('pur_demand as pd')->whereColumn('pd.item_id', 'd.item_id')->where('pd.kind', $f['source']));
        }
        if (($f['ordered'] ?? '') !== '') {
            $query->where('d.on_order', $f['ordered'] === 'yes' ? '>' : '=', 0);
        }

        $total = (clone $query)->count();
        $rows = $query
            ->orderByRaw('d.shortage > 0 DESC')->orderByDesc('d.priority')->orderBy('c.path')->orderBy('i.name')
            ->offset((int) ($f['offset'] ?? 0))->limit(self::PAGE)
            ->get([
                'i.uuid', 'i.code', 'i.name', 'i.part_number', 'i.unit_code', 'c.name as category', 'm.name as manufacturer',
                'd.required', 'd.stock', 'd.on_order', 'd.shortage', 'd.requests', 'd.priority', 'd.in_production',
                DB::raw("({$openRfq}) AS rfq_vendors"),
                DB::raw('EXISTS (SELECT 1 FROM pur_rfq_outdated o WHERE o.item_id = d.item_id) AS rfq_outdated'),
                DB::raw("(SELECT string_agg(DISTINCT pd.kind, ',') FROM pur_demand pd WHERE pd.item_id = d.item_id) AS sources"),
                DB::raw('COALESCE(fl.uuid, inv_default_image_uuid(i.package_id, i.category_id)) AS image_uuid'),
            ])
            ->map(function ($r) {
                $r->thumb = $r->image_uuid ? route('inventory.files.show', [$r->image_uuid, 'thumb']) : null;
                unset($r->image_uuid);
                foreach (['required', 'stock', 'on_order', 'shortage', 'in_production'] as $k) {
                    $r->{$k} = Num::plain($r->{$k});
                }

                return $r;
            });

        return response()->json(['rows' => $rows, 'total' => $total, 'hasMore' => ((int) ($f['offset'] ?? 0)) + $rows->count() < $total]);
    }

    /** Right panel: status, POs, where it is needed, quantity calculator, vendors. */
    public function show(Request $request, string $uuid): JsonResponse
    {
        $item = DB::table('inv_items as i')
            ->join('inv_categories as c', 'c.id', '=', 'i.category_id')
            ->leftJoin('inv_manufacturers as m', 'm.id', '=', 'i.manufacturer_id')
            ->leftJoin('pur_deficit as d', 'd.item_id', '=', 'i.id')
            ->leftJoin('files as fl', 'fl.id', '=', 'i.image_file_id')
            ->where('i.uuid', $uuid)->whereNull('i.deleted_at')
            ->first([
                'i.id', 'i.uuid', 'i.code', 'i.name', 'i.part_number', 'i.unit_code', 'i.pack_quantity', 'i.production_moq', 'i.min_stock',
                'c.name as category', 'c.path as category_path', 'm.name as manufacturer',
                'd.demand', 'd.stock', 'd.on_order', 'd.required', 'd.shortage', DB::raw(Demand::thumbSql() . ' AS image_uuid'),
            ]);
        abort_if($item === null, 404);

        if ($item->required === null) { // not in deficit (any more): compute the numbers anyway
            $item->stock = DB::table('inv_stock_levels')->where('item_id', $item->id)->sum('quantity');
            $item->on_order = DB::table('pur_on_order')->where('item_id', $item->id)->value('quantity') ?? 0;
            $item->demand = DB::table('pur_demand')->where('item_id', $item->id)->sum('quantity');
            $item->required = (float) $item->demand;
            $item->shortage = max(0, $item->required - (float) $item->stock - (float) $item->on_order);
        }

        $user = $request->user();
        $withPrice = $user->can('inventory.price.view');

        $rfqLines = DB::table('pur_rfq_lines as rl')->join('pur_rfqs as r', 'r.id', '=', 'rl.rfq_id')
            ->where('rl.item_id', $item->id)->whereIn('r.status', ['draft', 'sent', 'quoted'])
            ->get(['r.uuid', 'r.number', 'r.status', 'r.supplier_id', 'r.currency_code', 'rl.quantity', 'rl.unit_price', 'rl.needed_quantity']);

        $vendors = DB::table('inv_suppliers as s')
            ->leftJoin('inv_item_suppliers as isup', fn ($j) => $j->on('isup.supplier_id', '=', 's.id')->where('isup.item_id', '=', $item->id))
            ->leftJoin('inv_item_supplier_last_price as lp', 'lp.item_supplier_id', '=', 'isup.id')
            ->whereNull('s.deleted_at')->where('s.is_active', true)
            ->orderByRaw('COALESCE(isup.is_preferred, false) DESC')->orderByRaw('isup.id IS NULL')->orderBy('s.name')
            ->get(['s.id', 's.name', 's.currency_code', 's.country', 'isup.id as link_id', 'isup.is_preferred', 'isup.moq', 'isup.supplier_part_number',
                'lp.price', 'lp.currency_code as price_currency', 'lp.price_date',
                // the vendor supplies the item's category (or a category above it)
                DB::raw("EXISTS (SELECT 1 FROM pur_vendor_categories vc JOIN inv_categories k ON k.id = vc.category_id
                          WHERE vc.supplier_id = s.id AND k.path @> '" . preg_replace('/[^0-9.]/', '', (string) $item->category_path) . "'::ltree) AS in_category")])
            ->map(function ($v) use ($rfqLines, $withPrice) {
                $line = $rfqLines->firstWhere('supplier_id', $v->id);
                $v->linked = $v->link_id !== null;
                $v->in_category = (bool) $v->in_category;
                $v->is_preferred = (bool) $v->is_preferred;
                $v->moq = Num::plain($v->moq);
                $v->rfq_status = $line->status ?? null;     // draft = can be unticked
                $v->rfq_number = $line->number ?? null;
                $v->rfq_uuid = $line->uuid ?? null;
                $v->rfq_quantity = $line ? Num::plain($line->quantity) : null;
                $v->rfq_needed = $line ? Num::plain($line->needed_quantity ?? $line->quantity) : null;
                $v->price = $withPrice ? Num::plain($v->price) : null;
                $v->price_currency = $withPrice ? $v->price_currency : null;
                unset($v->link_id);

                return $v;
            });

        return response()->json([
            'item' => [
                'uuid' => $item->uuid, 'code' => $item->code, 'name' => $item->name, 'part_number' => $item->part_number,
                'unit' => $item->unit_code, 'category' => $item->category, 'manufacturer' => $item->manufacturer,
                'pack_quantity' => Num::plain($item->pack_quantity), 'production_moq' => Num::plain($item->production_moq),
                'image' => Demand::thumb($item->image_uuid, 'large'),
            ],
            'numbers' => [
                'demand' => Num::plain($item->demand), 'min_stock' => Num::plain($item->min_stock), 'stock' => Num::plain($item->stock),
                'on_order' => Num::plain($item->on_order), 'required' => Num::plain($item->required), 'shortage' => Num::plain($item->shortage),
            ],
            // open purchase requests and work orders with "Order parts"
            'requests' => DB::table('pur_demand as r')->leftJoin('users as u', 'u.id', '=', 'r.user_id')
                ->where('r.item_id', $item->id)->orderByDesc('r.priority')->orderByRaw('r.needed_by NULLS LAST')->orderBy('r.number')
                ->get(['r.uuid', 'r.kind', 'r.number', 'r.product', 'r.quantity', 'r.needed_by', 'r.priority', 'r.note', 'u.name as requested_by'])
                ->map(fn ($r) => tap($r, fn () => $r->quantity = Num::plain($r->quantity))),
            'orders' => DB::table('pur_po_lines as l')->join('pur_pos as p', 'p.id', '=', 'l.po_id')->join('inv_suppliers as s', 's.id', '=', 'p.supplier_id')
                ->where('l.item_id', $item->id)->whereNotIn('p.status', ['cancelled', 'closed'])
                ->orderByDesc('p.id')
                ->get(['p.uuid', 'p.number', 'p.status', 's.name as vendor', 'l.quantity', 'l.received_quantity'])
                ->map(fn ($r) => tap($r, function () use ($r): void {
                    $r->quantity = Num::plain($r->quantity);
                    $r->received_quantity = Num::plain($r->received_quantity);
                })),
            'vendors' => $vendors,
            'can' => [
                'rfq' => $user->can('purchase.rfq.manage'),
                'vendor' => $user->can('purchase.vendor.manage'),
                'price' => $withPrice,
            ],
        ]);
    }

    /** Tick / untick a vendor: the item goes into (or out of) the vendor's draft RFQ. */
    public function rfq(Request $request, string $uuid, RfqService $rfqs): JsonResponse
    {
        $data = $request->validate([
            'supplier_id' => ['required', 'integer', Rule::exists('inv_suppliers', 'id')->whereNull('deleted_at')],
            'quantity' => ['required_if:on,true', 'nullable', 'numeric', 'gt:0', 'max:99999999'],
            'on' => ['required', 'boolean'],
        ]);
        $itemId = (int) DB::table('inv_items')->where('uuid', $uuid)->whereNull('deleted_at')->value('id');
        abort_if($itemId === 0, 404);

        $this->guardWrite(fn () => $data['on']
            ? $rfqs->add($itemId, (int) $data['supplier_id'], (string) $data['quantity'], (int) $request->user()->id)
            : $rfqs->remove($itemId, (int) $data['supplier_id']));

        return response()->json(['ok' => true]);
    }

    /** Quantity changed in the calculator: update it in all draft RFQs of the item. */
    public function quantity(Request $request, string $uuid): JsonResponse
    {
        $data = $request->validate(['quantity' => ['required', 'numeric', 'gt:0', 'max:99999999']]);
        $itemId = (int) DB::table('inv_items')->where('uuid', $uuid)->whereNull('deleted_at')->value('id');
        abort_if($itemId === 0, 404);

        $needed = RfqService::shortage($itemId) ?? (string) $data['quantity'];
        $count = $this->guardWrite(fn () => DB::table('pur_rfq_lines')->where('item_id', $itemId)
            ->whereIn('rfq_id', DB::table('pur_rfqs')->where('status', 'draft')->select('id'))
            ->update(['quantity' => $data['quantity'], 'needed_quantity' => $needed, 'updated_at' => now()]));

        return response()->json(['updated' => $count]);
    }

    /** RE-RFQ: the open RFQs of the item get the new quantity (sent ones go back to draft, to be sent again). */
    public function requote(Request $request, string $uuid, RfqService $rfqs): JsonResponse
    {
        $data = $request->validate(['quantity' => ['required', 'numeric', 'gt:0', 'max:99999999']]);
        $itemId = (int) DB::table('inv_items')->where('uuid', $uuid)->whereNull('deleted_at')->value('id');
        abort_if($itemId === 0, 404);
        $numbers = $this->guardWrite(fn () => $rfqs->requote($itemId, (string) $data['quantity'], (int) $request->user()->id));

        return response()->json(['rfqs' => $numbers]);
    }

    /** Star: preferred vendor for this item (several allowed). */
    public function preferred(Request $request, string $uuid): JsonResponse
    {
        $data = $request->validate(['supplier_id' => ['required', 'integer', Rule::exists('inv_suppliers', 'id')]]);
        $itemId = (int) DB::table('inv_items')->where('uuid', $uuid)->whereNull('deleted_at')->value('id');
        abort_if($itemId === 0, 404);

        $this->guardWrite(function () use ($itemId, $data): void {
            $link = DB::table('inv_item_suppliers')->where('item_id', $itemId)->where('supplier_id', $data['supplier_id'])->first(['id', 'is_preferred']);
            if ($link === null) {
                DB::table('inv_item_suppliers')->insert(['item_id' => $itemId, 'supplier_id' => $data['supplier_id'], 'is_preferred' => true]);
            } else {
                DB::table('inv_item_suppliers')->where('id', $link->id)->update(['is_preferred' => ! $link->is_preferred, 'updated_at' => now()]);
            }
        });

        return response()->json(['ok' => true]);
    }

    /** Supplier MOQ for this item (shown in the calculator). */
    public function moq(Request $request, string $uuid): JsonResponse
    {
        $data = $request->validate([
            'supplier_id' => ['required', 'integer', Rule::exists('inv_suppliers', 'id')],
            'moq' => ['nullable', 'numeric', 'gt:0', 'max:99999999'],
        ]);
        $itemId = (int) DB::table('inv_items')->where('uuid', $uuid)->whereNull('deleted_at')->value('id');
        abort_if($itemId === 0, 404);

        $this->guardWrite(function () use ($itemId, $data): void {
            $updated = DB::table('inv_item_suppliers')->where('item_id', $itemId)->where('supplier_id', $data['supplier_id'])
                ->update(['moq' => $data['moq'] ?? null, 'updated_at' => now()]);
            if ($updated === 0) {
                DB::table('inv_item_suppliers')->insert(['item_id' => $itemId, 'supplier_id' => $data['supplier_id'], 'moq' => $data['moq'] ?? null]);
            }
        });

        return response()->json(['ok' => true]);
    }
}
