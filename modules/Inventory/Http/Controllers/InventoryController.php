<?php

declare(strict_types=1);

namespace Modules\Inventory\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/** Inventory start page. The item list with search arrives in step 4. */
final class InventoryController extends Controller
{
    public function index(): Response
    {
        $sections = DB::table('inv_sections as s')
            ->whereNull('s.deleted_at')
            ->where('s.is_active', true)
            ->orderBy('s.sort')->orderBy('s.name')
            ->get([
                's.id', 's.name', 's.icon_svg',
                DB::raw('(SELECT count(*) FROM inv_items i WHERE i.section_id = s.id AND i.deleted_at IS NULL) AS items_count'),
                DB::raw('(SELECT count(*) FROM inv_categories c WHERE c.section_id = s.id AND c.deleted_at IS NULL) AS categories_count'),
            ]);

        return Inertia::render('inventory/Index', ['sections' => $sections]);
    }
}
