<?php

declare(strict_types=1);

namespace Modules\Purchase\Http\Controllers;

use App\Core\Http\Concerns\HandlesDatabaseWrites;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Purchase\Services\Demand;
use Modules\Purchase\Support\Num;

/**
 * Items below their minimum stock. They may be bought, but only "Add to Production Deficit"
 * puts them into the deficit list (as a request with source 'min_stock').
 */
final class MinStockController extends Controller
{
    use HandlesDatabaseWrites;

    public function index(Request $request): Response
    {
        Demand::closeSatisfiedMinStock();
        $f = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'added' => ['nullable', Rule::in(['', 'no', 'yes'])],
            'category' => ['nullable', 'integer'],
        ]);

        $query = DB::table('pur_min_stock as ms')
            ->join('inv_items as i', 'i.id', '=', 'ms.item_id')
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
        if (($f['added'] ?? '') !== '') {
            $f['added'] === 'yes' ? $query->whereNotNull('ms.request_uuid') : $query->whereNull('ms.request_uuid');
        }
        if (! empty($f['category'])) {
            $query->whereRaw('c.path <@ (SELECT path FROM inv_categories WHERE id = ?)', [$f['category']]);
        }

        return Inertia::render('purchase/MinStock', [
            'filters' => ['q' => $f['q'] ?? '', 'added' => $f['added'] ?? '', 'category' => $f['category'] ?? null],
            'categories' => DB::table('inv_categories as c')->join('inv_sections as s', 's.id', '=', 'c.section_id')
                ->whereNull('c.deleted_at')->orderBy('s.sort')->orderBy('c.path')->get(['c.id', 'c.name', 'c.depth', 's.name as section']),
            'rows' => $query->orderByRaw('ms.request_uuid IS NOT NULL')->orderBy('c.path')->orderBy('i.name')->limit(1000)
                ->get(['i.uuid', 'i.code', 'i.name', 'i.part_number', 'i.unit_code', 'c.name as category', 'm.name as manufacturer',
                    'ms.min_stock', 'ms.stock', 'ms.on_order', 'ms.suggested', 'ms.request_uuid',
                    DB::raw('(SELECT number FROM pur_requests r WHERE r.uuid = ms.request_uuid) AS request_number'),
                    DB::raw(Demand::thumbSql() . ' AS image_uuid')])
                ->map(function ($r) {
                    foreach (['min_stock', 'stock', 'on_order', 'suggested'] as $k) {
                        $r->{$k} = Num::plain($r->{$k});
                    }
                    $r->thumb = Demand::thumb($r->image_uuid);
                    unset($r->image_uuid);

                    return $r;
                }),
        ]);
    }

    /** Add to Production Deficit: a request to bring the stock up to the minimum (or the level entered). */
    public function add(Request $request, string $uuid): RedirectResponse
    {
        $data = $request->validate(['level' => ['nullable', 'numeric', 'gt:0', 'max:99999999']]);
        $item = DB::table('inv_items')->where('uuid', $uuid)->whereNull('deleted_at')->first(['id', 'name', 'min_stock']);
        abort_if($item === null, 404);
        if (DB::table('pur_requests')->where('item_id', $item->id)->where('source', 'min_stock')->where('status', 'open')->exists()) {
            throw ValidationException::withMessages(['general' => "{$item->name} is already in the Production Deficit."]);
        }

        $this->guardWrite(fn () => DB::table('pur_requests')->insert([
            'item_id' => $item->id,
            'quantity' => $data['level'] ?? $item->min_stock,   // stock level to reach
            'source' => 'min_stock',
            'note' => 'Minimum stock',
            'requested_by' => $request->user()->id,
            'approved_by' => $request->user()->id,
            'approved_at' => now(),
        ]));

        return back()->with('success', "{$item->name} added to the Production Deficit.");
    }

    public function remove(Request $request, string $uuid): RedirectResponse
    {
        $item = DB::table('inv_items')->where('uuid', $uuid)->first(['id', 'name']);
        abort_if($item === null, 404);
        $this->guardWrite(fn () => DB::table('pur_requests')->where('item_id', $item->id)->where('source', 'min_stock')->where('status', 'open')
            ->update(['status' => 'cancelled', 'closed_by' => $request->user()->id, 'closed_at' => now(), 'updated_at' => now()]));

        return back()->with('success', "{$item->name} removed from the Production Deficit.");
    }
}
