<?php

declare(strict_types=1);

namespace Modules\Sales\Http\Controllers;

use App\Core\Http\Concerns\HandlesDatabaseWrites;
use App\Http\Controllers\Controller;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Products Catalog: the products selected for sale (Sales → Products Catalog, Inventory → Products Catalog)
 * and its settings (Sales → Settings → Catalog Settings).
 */
final class CatalogController extends Controller
{
    use HandlesDatabaseWrites;

    private const LIMIT = 500;

    /** The catalog with the stock in every warehouse. $area = sales | inventory (only the tabs differ). */
    public function index(Request $request, string $area = 'sales'): Response
    {
        $f = $request->validate(['q' => ['nullable', 'string', 'max:100'], 'category' => ['nullable', 'integer']]);
        $warehouses = DB::table('inv_warehouses')->where('is_active', true)->orderBy('sort')->orderBy('name')->get(['id', 'code', 'name']);
        $q = DB::table('inv_items as i')->join('sal_catalog as sc', 'sc.item_id', '=', 'i.id')
            ->leftJoin('inv_categories as c', 'c.id', '=', 'i.category_id')
            ->leftJoin('inv_sections as s', 's.id', '=', 'c.section_id')
            ->leftJoin('inv_manufacturers as m', 'm.id', '=', 'i.manufacturer_id')
            ->leftJoin('files as fl', 'fl.id', '=', 'i.image_file_id')
            ->leftJoin('sal_list_prices as p', 'p.item_id', '=', 'i.id');
        $this->filter($q, $f);
        $total = (clone $q)->count();
        $rows = $q->orderBy('s.sort')->orderBy('c.path')->orderBy('i.name')->limit(self::LIMIT)
            ->get(['i.id', 'i.uuid', 'i.code', 'i.name', 'i.part_number', 'i.description', 'i.status', 'i.unit_code', 'i.is_assembly', 'i.lifecycle',
                'c.name as category', 's.name as section', 'm.name as manufacturer', 'p.price', 'p.currency_code',
                DB::raw('COALESCE(fl.uuid, inv_default_image_uuid(i.package_id, i.category_id)) AS image_uuid')]);
        $ids = $rows->pluck('id')->all();
        $levels = DB::table('inv_stock_levels')->whereIn('item_id', $ids ?: [0])->groupBy('item_id', 'warehouse_id')
            ->selectRaw('item_id, warehouse_id, sum(quantity) AS q')->get()->groupBy('item_id');
        $reserved = DB::selectOne("SELECT to_regclass('prd_reservations') IS NOT NULL AS ok")->ok
            ? DB::table('prd_reservations')->whereIn('item_id', $ids ?: [0])->groupBy('item_id')->selectRaw('item_id, sum(quantity) AS q')->pluck('q', 'item_id')
            : collect();
        $docs = DB::table('crm_document_items as di')->join('crm_documents as d', 'd.id', '=', 'di.document_id')->whereIn('di.item_id', $ids ?: [0])
            ->where('d.is_active', true)->orderBy('d.title')->get(['di.item_id', 'd.uuid', 'd.title'])->groupBy('item_id');
        $num = fn ($v) => $v === null ? null : rtrim(rtrim(number_format((float) $v, 4, '.', ''), '0'), '.');
        $showPrice = $request->user()->can('sales.order.view');
        $rows = $rows->map(function ($r) use ($levels, $reserved, $docs, $num, $showPrice) {
            $by = collect($levels[$r->id] ?? [])->pluck('q', 'warehouse_id');
            $total = (float) $by->sum();
            $res = (float) ($reserved[$r->id] ?? 0);

            return [
                'uuid' => $r->uuid, 'code' => $r->code, 'name' => $r->name, 'part_number' => $r->part_number, 'description' => $r->description,
                'status' => $r->status, 'unit' => $r->unit_code, 'is_assembly' => (bool) $r->is_assembly, 'lifecycle' => $r->lifecycle,
                'category' => $r->category, 'section' => $r->section, 'manufacturer' => $r->manufacturer,
                'thumb' => $r->image_uuid ? route('inventory.files.show', [$r->image_uuid, 'thumb']) : null,
                'image' => $r->image_uuid ? route('inventory.files.show', [$r->image_uuid, 'large']) : null,
                'stock' => $by->map(fn ($v) => $num($v))->all(), 'total' => $num($total), 'reserved' => $num($res), 'free' => $num($total - $res),
                'price' => $showPrice ? $num($r->price) : null, 'currency' => $showPrice ? $r->currency_code : null,
                'documents' => collect($docs[$r->id] ?? [])->map(fn ($d) => ['uuid' => $d->uuid, 'title' => $d->title])->values(),
            ];
        });

        return Inertia::render('sales/Catalog', [
            'area' => $area,
            'filters' => ['q' => $f['q'] ?? '', 'category' => isset($f['category']) ? (int) $f['category'] : null],
            'warehouses' => $warehouses,
            'rows' => $rows,
            'total' => $total,
            'limit' => self::LIMIT,
            'categories' => $this->categories(true),
            'can' => ['manage' => $request->user()->can('sales.catalog.manage'), 'inventory' => $request->user()->can('inventory.item.view'),
                'documents' => $request->user()->can('sales.crm.use')],
        ]);
    }

    /** Catalog Settings: products of the allowed categories, in / out of the catalog. */
    public function settings(Request $request): Response
    {
        $f = $request->validate(['q' => ['nullable', 'string', 'max:100'], 'category' => ['nullable', 'integer'], 'show' => ['nullable', 'in:all,in,out']]);
        $show = $f['show'] ?? 'in';
        $q = DB::table('inv_items as i')->join('sal_catalog_categories as cc', 'cc.category_id', '=', 'i.category_id')
            ->leftJoin('inv_categories as c', 'c.id', '=', 'i.category_id')
            ->leftJoin('inv_sections as s', 's.id', '=', 'c.section_id')
            ->leftJoin('files as fl', 'fl.id', '=', 'i.image_file_id')
            ->whereNull('i.deleted_at')
            ->when($show === 'in', fn ($x) => $x->where('i.in_catalog', true))
            ->when($show === 'out', fn ($x) => $x->where('i.in_catalog', false));
        $this->filter($q, $f);
        $total = (clone $q)->count();
        $rows = $q->orderBy('s.sort')->orderBy('c.path')->orderBy('i.name')->limit(self::LIMIT)
            ->get(['i.uuid', 'i.code', 'i.name', 'i.part_number', 'i.status', 'i.is_assembly', 'i.in_catalog', 'c.name as category', 's.name as section',
                DB::raw('COALESCE(fl.uuid, inv_default_image_uuid(i.package_id, i.category_id)) AS image_uuid'),
                DB::raw('COALESCE((SELECT sum(quantity) FROM inv_stock_levels sl WHERE sl.item_id = i.id), 0) AS stock')])
            ->map(function ($r) {
                $r->thumb = $r->image_uuid ? route('inventory.files.show', [$r->image_uuid, 'thumb']) : null;
                $r->stock = rtrim(rtrim(number_format((float) $r->stock, 4, '.', ''), '0'), '.');
                unset($r->image_uuid);

                return $r;
            });

        return Inertia::render('sales/CatalogSettings', [
            'filters' => ['q' => $f['q'] ?? '', 'category' => isset($f['category']) ? (int) $f['category'] : null, 'show' => $show],
            'rows' => $rows,
            'total' => $total,
            'limit' => self::LIMIT,
            'counts' => [
                'in' => DB::table('sal_catalog')->count(),
                // flagged products whose category no longer allows the catalog (hidden, come back when it is allowed again)
                'hidden' => DB::table('inv_items')->where('in_catalog', true)->whereNull('deleted_at')
                    ->whereNotIn('category_id', DB::table('sal_catalog_categories')->select('category_id'))->count(),
            ],
            'categories' => $this->categories(false),
            'canCategories' => $request->user()->can('inventory.settings.manage'),
        ]);
    }

    /** Add / remove products (only of the allowed categories). */
    public function save(Request $request): JsonResponse
    {
        $d = $request->validate(['uuids' => ['required', 'array', 'min:1', 'max:1000'], 'uuids.*' => ['uuid'], 'in_catalog' => ['required', 'boolean']]);
        $ids = DB::table('inv_items')->whereIn('uuid', $d['uuids'])->whereNull('deleted_at')
            ->whereIn('category_id', DB::table('sal_catalog_categories')->select('category_id'))->pluck('id');
        if ($ids->isEmpty()) {
            throw ValidationException::withMessages(['uuids' => 'These products are in categories without the Products Catalog.']);
        }
        $n = $this->guardWrite(fn () => DB::table('inv_items')->whereIn('id', $ids)->where('in_catalog', '<>', $d['in_catalog'])
            ->update(['in_catalog' => $d['in_catalog'], 'updated_by' => $request->user()->id, 'updated_at' => now()]));

        return response()->json(['changed' => $n, 'in' => DB::table('sal_catalog')->count()]);
    }

    /** Search words, category (with its subcategories). */
    private function filter(Builder $q, array $f): void
    {
        if (! empty($f['category'])) {
            $path = DB::table('inv_categories')->where('id', $f['category'])->value('path');
            if ($path !== null) {
                $q->whereIn('i.category_id', DB::table('inv_categories')->whereRaw('path <@ ?::ltree', [$path])->select('id'));
            }
        }
        $words = preg_split('/\s+/u', trim((string) ($f['q'] ?? '')), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if ($words !== []) {
            $q->whereIn('i.id', function ($sub) use ($words): void {
                $sub->select('item_id')->from('inv_item_search');
                foreach (array_slice($words, 0, 6) as $word) {
                    $sub->whereRaw('search_text LIKE erp_search_normalize(?)', ['%' . addcslashes(mb_strtolower($word), '%_\\') . '%']);
                }
            });
        }
    }

    /**
     * Categories for the filter: the allowed ones (and their subcategories), grouped by section.
     * $withProducts = only those that have catalog products.
     *
     * @return list<array{id: int, name: string, section: string, depth: int, n: int}>
     */
    private function categories(bool $withProducts): array
    {
        return DB::table('inv_categories as c')->join('sal_catalog_categories as cc', 'cc.category_id', '=', 'c.id')
            ->join('inv_sections as s', 's.id', '=', 'c.section_id')
            ->orderBy('s.sort')->orderBy('s.name')->orderBy('c.path')
            ->get(['c.id', 'c.name', 'c.depth', 's.name as section',
                DB::raw('(SELECT count(*) FROM sal_catalog k JOIN inv_items i ON i.id = k.item_id JOIN inv_categories x ON x.id = i.category_id WHERE x.path <@ c.path) AS n')])
            ->filter(fn ($c) => ! $withProducts || $c->n > 0)
            ->map(fn ($c) => ['id' => (int) $c->id, 'name' => $c->name, 'section' => $c->section, 'depth' => (int) $c->depth, 'n' => (int) $c->n])
            ->values()->all();
    }
}
