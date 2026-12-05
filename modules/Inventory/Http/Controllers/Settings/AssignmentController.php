<?php

declare(strict_types=1);

namespace Modules\Inventory\Http\Controllers\Settings;

use App\Core\Http\Concerns\HandlesDatabaseWrites;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Which technical attributes a section or category uses (inherited by subcategories). */
final class AssignmentController extends Controller
{
    use HandlesDatabaseWrites;

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'section_id' => ['nullable', 'required_without:category_id', 'integer', Rule::exists('inv_sections', 'id')],
            'category_id' => ['nullable', 'required_without:section_id', 'integer', Rule::exists('inv_categories', 'id')],
            'attribute_id' => ['required', 'integer', Rule::exists('inv_attribute_definitions', 'id')],
            'is_required' => ['boolean'],
            'is_filter' => ['boolean'],
            'show_in_list' => ['boolean'],
        ]);

        if (! empty($data['category_id'])) {
            $data['section_id'] = null;
        }

        $target = ! empty($data['category_id']) ? ['category_id' => $data['category_id']] : ['section_id' => $data['section_id']];
        $data['sort'] = (int) DB::table('inv_attribute_assignments')->where($target)->max('sort') + 10;

        $this->guardWrite(fn () => DB::table('inv_attribute_assignments')->insert($data));

        return back()->with('success', 'Attribute added.');
    }

    public function update(Request $request, int $assignment): RedirectResponse
    {
        $data = $request->validate([
            'is_required' => ['required', 'boolean'],
            'is_filter' => ['required', 'boolean'],
            'show_in_list' => ['required', 'boolean'],
            'sort' => ['required', 'integer', 'min:0', 'max:100000'],
        ]);

        $this->guardWrite(fn () => DB::table('inv_attribute_assignments')->where('id', $assignment)->update($data));

        return back()->with('success', 'Attribute settings saved.');
    }

    public function destroy(int $assignment): RedirectResponse
    {
        $this->guardWrite(fn () => DB::table('inv_attribute_assignments')->where('id', $assignment)->delete());

        return back()->with('success', 'Attribute removed from the category. Values already entered in items are kept.');
    }
}
