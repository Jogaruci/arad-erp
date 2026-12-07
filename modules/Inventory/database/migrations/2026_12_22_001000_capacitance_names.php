<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Modules\Inventory\Services\CategorySchema;
use Modules\Inventory\Services\ItemAttributes;

/**
 * Capacitance is now written in µF up to 10 000 µF and in F above (never mF):
 * automatic item names that still say "1.5mF" are built again ("1500µF").
 * Names typed by hand are not touched.
 */
return new class extends Migration
{
    public function up(): void
    {
        $schemas = app(CategorySchema::class);
        $values = app(ItemAttributes::class);
        $cache = [];
        DB::table('inv_items')->whereNull('deleted_at')->where('name_is_auto', true)->where('name', 'like', '%mF%')
            ->orderBy('id')->get(['id', 'category_id'])
            ->each(function ($item) use ($schemas, $values, &$cache): void {
                $schema = $cache[$item->category_id] ??= $schemas->for((int) $item->category_id);
                $values->refreshName((int) $item->id, $schema);
            });
    }

    public function down(): void
    {
        // names stay as they are
    }
};
