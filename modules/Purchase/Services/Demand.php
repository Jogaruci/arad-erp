<?php

declare(strict_types=1);

namespace Modules\Purchase\Services;

use Illuminate\Support\Facades\DB;

final class Demand
{
    /** Minimum stock requests are done once the stock is back at the minimum (the quantity of the request). */
    public static function closeSatisfiedMinStock(): void
    {
        DB::update("UPDATE pur_requests r SET status = 'closed', closed_at = now(), updated_at = now(), note = COALESCE(r.note || ' · ', '') || 'stock reached the minimum'
                     WHERE r.source = 'min_stock' AND r.status = 'open'
                       AND COALESCE((SELECT sum(quantity) FROM inv_stock_levels sl WHERE sl.item_id = r.item_id), 0) >= r.quantity");
    }

    /** thumbnail url of an item photo or the default package photo */
    public static function thumbSql(string $alias = 'i', string $files = 'fl'): string
    {
        return "COALESCE({$files}.uuid, inv_default_image_uuid({$alias}.package_id, {$alias}.category_id))";
    }

    public static function thumb(?string $uuid, string $size = 'thumb'): ?string
    {
        return $uuid ? route('inventory.files.show', [$uuid, $size]) : null;
    }
}
