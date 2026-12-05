<?php

declare(strict_types=1);

namespace Modules\Inventory\Http\Controllers\Settings;

use App\Core\Http\Concerns\HandlesDatabaseWrites;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Inventory\Support\ItemFields;

/** Extra columns of the item list (besides Code, icon, Name, Part No., Category, Image). */
final class ListColumnsController extends Controller
{
    use HandlesDatabaseWrites;

    public function index(): Response
    {
        $row = DB::table('settings')->where('module_code', 'inventory')->where('key', 'list.extra_columns')->first(['value', 'version']);

        return Inertia::render('inventory/settings/ListColumns', [
            'available' => ItemFields::LIST_COLUMNS,
            'selected' => $row ? (array) json_decode((string) $row->value, true) : [],
            'version' => $row->version ?? 0,
            'attributeColumns' => DB::table('inv_attribute_assignments as a')
                ->join('inv_attribute_definitions as d', 'd.id', '=', 'a.attribute_id')
                ->leftJoin('inv_categories as c', 'c.id', '=', 'a.category_id')
                ->leftJoin('inv_sections as s', 's.id', '=', DB::raw('COALESCE(a.section_id, c.section_id)'))
                ->where('a.show_in_list', true)
                ->orderBy('s.sort')->orderBy('d.name')
                ->get(['d.name', 's.name as section', 'c.name as category']),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'columns' => ['array'],
            'columns.*' => [Rule::in(array_keys(ItemFields::LIST_COLUMNS))],
            'version' => ['required', 'integer'],
        ]);
        $value = json_encode(array_values(array_unique($data['columns'] ?? [])));

        $this->guardWrite(function () use ($data, $value): void {
            $id = DB::table('settings')->where('module_code', 'inventory')->where('key', 'list.extra_columns')->value('id');
            if ($id === null) {
                DB::table('settings')->insert([
                    'module_code' => 'inventory', 'key' => 'list.extra_columns', 'value' => $value,
                    'updated_by' => request()->user()->id,
                ]);
            } else {
                $this->updateVersioned('settings', (int) $id, (int) $data['version'], [
                    'value' => $value, 'updated_by' => request()->user()->id,
                ]);
            }
        });

        return back()->with('success', 'List columns saved.');
    }
}
