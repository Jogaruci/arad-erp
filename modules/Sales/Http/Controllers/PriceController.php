<?php

declare(strict_types=1);

namespace Modules\Sales\Http\Controllers;

use App\Core\Http\Concerns\HandlesDatabaseWrites;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Price list (catalogue price of products with "Enable Assembly") and customer categories:
 * a category is a % of the list price = the suggested price in a sales order (same % for all products).
 */
final class PriceController extends Controller
{
    use HandlesDatabaseWrites;

    public function index(Request $request): Response
    {
        $f = $request->validate(['q' => ['nullable', 'string', 'max:100'], 'missing' => ['nullable', 'string', 'max:5']]);
        $query = DB::table('inv_items as i')
            ->leftJoin('sal_list_prices as p', 'p.item_id', '=', 'i.id')
            ->leftJoin('inv_categories as c', 'c.id', '=', 'i.category_id')
            ->leftJoin('files as fl', 'fl.id', '=', 'i.image_file_id')
            ->leftJoin('users as u', 'u.id', '=', 'p.updated_by')
            ->whereNull('i.deleted_at')->whereIn('i.id', DB::table('sal_catalog')->select('item_id'));   // the price list = Products Catalog
        if ($request->boolean('missing')) {
            $query->whereNull('p.item_id');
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

        return Inertia::render('sales/Prices', [
            'filters' => ['q' => $f['q'] ?? '', 'missing' => $request->boolean('missing')],
            'rows' => $query->orderBy('c.path')->orderBy('i.name')->limit(1000)
                ->get(['i.uuid', 'i.code', 'i.name', 'i.part_number', 'i.status', 'c.name as category', 'p.price', 'p.currency_code', 'p.updated_at',
                    'u.name as updated_by', DB::raw('COALESCE(fl.uuid, inv_default_image_uuid(i.package_id, i.category_id)) AS image_uuid')])
                ->map(function ($r) {
                    $r->price = $r->price === null ? null : rtrim(rtrim((string) $r->price, '0'), '.');
                    $r->thumb = $r->image_uuid ? route('inventory.files.show', [$r->image_uuid, 'thumb']) : null;
                    unset($r->image_uuid);

                    return $r;
                }),
            'categories' => DB::table('sal_customer_categories as cc')->orderBy('cc.sort')->orderBy('cc.name')
                ->get(['cc.id', 'cc.name', 'cc.price_percent', 'cc.is_active',
                    DB::raw('(SELECT count(*) FROM sal_customers c WHERE c.category_id = cc.id) AS customers')]),
            'currencies' => DB::table('currencies')->where('is_active', true)->orderBy('sort')->pluck('code'),
            'canEdit' => $request->user()->can('sales.price.manage'),
        ]);
    }

    public function savePrice(Request $request, string $uuid): JsonResponse
    {
        $data = $request->validate([
            'price' => ['nullable', 'numeric', 'min:0', 'max:999999999'],
            'currency_code' => ['required', Rule::exists('currencies', 'code')],
        ]);
        $itemId = DB::table('inv_items')->where('uuid', $uuid)->whereNull('deleted_at')->value('id');
        abort_if($itemId === null, 404);
        $this->guardWrite(fn () => $data['price'] === null || $data['price'] === ''
            ? DB::table('sal_list_prices')->where('item_id', $itemId)->delete()
            : DB::table('sal_list_prices')->upsert(
                [['item_id' => $itemId, 'price' => $data['price'], 'currency_code' => $data['currency_code'], 'updated_by' => $request->user()->id, 'updated_at' => now()]],
                ['item_id'], ['price', 'currency_code', 'updated_by', 'updated_at']));

        return response()->json(['ok' => true]);
    }

    /** Whole category list (order = position). Categories with customers are deactivated, not deleted. */
    public function categories(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'categories' => ['array', 'max:50'],
            'categories.*.id' => ['nullable', 'integer'],
            'categories.*.name' => ['required', 'string', 'max:60', 'distinct:ignore_case'],
            'categories.*.price_percent' => ['required', 'numeric', 'gt:0', 'max:1000'],
            'categories.*.is_active' => ['required', 'boolean'],
        ], ['categories.*.name.distinct' => 'Every category needs its own name.']);

        $this->guardWrite(function () use ($data): void {
            $keep = [];
            foreach ($data['categories'] ?? [] as $i => $c) {
                $row = ['name' => trim($c['name']), 'price_percent' => $c['price_percent'], 'is_active' => $c['is_active'], 'sort' => ($i + 1) * 10, 'updated_at' => now()];
                if (! empty($c['id']) && DB::table('sal_customer_categories')->where('id', $c['id'])->exists()) {
                    DB::table('sal_customer_categories')->where('id', $c['id'])->update($row);
                    $keep[] = (int) $c['id'];
                } else {
                    $keep[] = (int) DB::table('sal_customer_categories')->insertGetId($row);
                }
            }
            foreach (DB::table('sal_customer_categories')->whereNotIn('id', $keep ?: [0])->pluck('id') as $id) {
                DB::table('sal_customers')->where('category_id', $id)->exists()
                    ? DB::table('sal_customer_categories')->where('id', $id)->update(['is_active' => false])
                    : DB::table('sal_customer_categories')->where('id', $id)->delete();
            }
        });

        return back()->with('success', 'Customer categories saved.');
    }
}
