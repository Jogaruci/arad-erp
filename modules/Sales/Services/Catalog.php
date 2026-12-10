<?php

declare(strict_types=1);

namespace Modules\Sales\Services;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Products Catalog: the products selected for sale.
 *  - a category allows the catalog (inv_categories.catalog_allowed) – also for all its subcategories,
 *  - a product of such a category is in the catalog when inv_items.in_catalog is on.
 * Sales offers only catalog products (quotations, PI, sales orders, lead products).
 * A product whose category is switched off keeps its flag and comes back when the category is on again.
 */
final class Catalog
{
    /** Only products in the catalog (column $column holds the item id). */
    public static function only(Builder $q, string $column = 'i.id'): Builder
    {
        return $q->whereIn($column, DB::table('sal_catalog')->select('item_id'));
    }

    public static function contains(int $itemId): bool
    {
        return DB::table('sal_catalog')->where('item_id', $itemId)->exists();
    }

    public static function categoryAllowed(?int $categoryId): bool
    {
        return $categoryId !== null && DB::table('sal_catalog_categories')->where('category_id', $categoryId)->exists();
    }

    /**
     * New products of a document must be in the catalog; products already on the document may stay.
     *
     * @param  list<int|null>  $itemIds
     * @param  list<int>  $keep  item ids already on the document
     */
    public static function assert(array $itemIds, array $keep = [], string $field = 'lines'): void
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $itemIds))));
        $check = array_values(array_diff($ids, array_map('intval', $keep)));
        if ($check === []) {
            return;
        }
        $ok = DB::table('sal_catalog')->whereIn('item_id', $check)->pluck('item_id')->map(fn ($v) => (int) $v)->all();
        $bad = array_diff($check, $ok);
        if ($bad !== []) {
            $names = DB::table('inv_items')->whereIn('id', $bad)->get(['part_number', 'code'])->map(fn ($r) => $r->part_number ?: $r->code)->implode(', ');
            throw ValidationException::withMessages([$field => "Not in the Products Catalog: {$names}. Sales can offer only catalog products."]);
        }
    }
}
