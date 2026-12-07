<?php

declare(strict_types=1);

namespace Modules\Inventory\Http\Controllers\Settings;

use App\Core\Http\Concerns\HandlesDatabaseWrites;
use App\Core\Support\Settings;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Inventory\Services\ListLayouts;

/** Inventory Settings -> List layouts: columns of the item list per section / category, normal and "Edit" view. */
final class ListLayoutController extends Controller
{
    use HandlesDatabaseWrites;

    public function __construct(private readonly ListLayouts $layouts)
    {
    }

    public function index(): Response
    {
        $categories = DB::table('inv_categories')->whereNull('deleted_at')->orderBy('path')
            ->get(['id', 'section_id', 'parent_id', 'name', 'sort', 'depth']);

        return Inertia::render('inventory/settings/ListLayouts', [
            'enabled' => $this->layouts->enabled(),
            'sections' => DB::table('inv_sections')->whereNull('deleted_at')->orderBy('sort')->orderBy('name')->get(['id', 'name']),
            'categories' => $this->tree($categories->all()),
            // which scopes have their own layout (marked in the tree)
            'own' => DB::table('inv_list_layouts')->get(['section_id', 'category_id', 'view']),
        ]);
    }

    /** Columns of one scope: own (or null), what it inherits, and what can be chosen. */
    public function show(Request $request): JsonResponse
    {
        [$sectionId, $categoryId, $view] = $this->scope($request);
        $ownRow = DB::table('inv_list_layouts')->where('view', $view)
            ->when($categoryId, fn ($q) => $q->where('category_id', $categoryId), fn ($q) => $q->where('section_id', $sectionId))
            ->first(['columns', 'version']);

        // what this scope gets without its own layout
        if ($categoryId) {
            $parentId = DB::table('inv_categories')->where('id', $categoryId)->value('parent_id');
            $inherited = $parentId ? $this->layouts->resolve($sectionId, (int) $parentId, $view) : $this->layouts->resolve($sectionId, null, $view);
        } else {
            $inherited = ['columns' => $this->layouts->defaultColumns($sectionId, null, $view), 'source' => ['type' => 'default', 'id' => null, 'name' => 'Default']];
        }

        return response()->json([
            'own' => $ownRow ? array_values((array) json_decode((string) $ownRow->columns, true)) : null,
            'version' => $ownRow->version ?? 0,
            'inherited' => $inherited,
            'available' => $this->layouts->available($sectionId, $categoryId),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        [$sectionId, $categoryId, $view] = $this->scope($request);
        $allowed = array_column($this->layouts->available($sectionId, $categoryId), 'key');
        $data = $request->validate([
            'columns' => ['present', 'array', 'max:30'],
            'columns.*' => ['string', Rule::in($allowed)],
            'version' => ['required', 'integer'],
        ]);
        $columns = json_encode(array_values(array_unique($data['columns'])));

        $this->guardWrite(function () use ($sectionId, $categoryId, $view, $columns, $data, $request): void {
            $id = DB::table('inv_list_layouts')->where('view', $view)
                ->when($categoryId, fn ($q) => $q->where('category_id', $categoryId), fn ($q) => $q->where('section_id', $sectionId))
                ->value('id');
            if ($id === null) {
                DB::table('inv_list_layouts')->insert([
                    'section_id' => $categoryId ? null : $sectionId, 'category_id' => $categoryId, 'view' => $view,
                    'columns' => $columns, 'updated_by' => $request->user()->id,
                ]);
            } else {
                $this->updateVersioned('inv_list_layouts', (int) $id, (int) $data['version'], ['columns' => $columns, 'updated_by' => $request->user()->id, 'updated_at' => now()]);
            }
        });

        return back()->with('success', 'Columns saved.');
    }

    /** Back to the inherited columns. */
    public function destroy(Request $request): RedirectResponse
    {
        [$sectionId, $categoryId, $view] = $this->scope($request);
        DB::table('inv_list_layouts')->where('view', $view)
            ->when($categoryId, fn ($q) => $q->where('category_id', $categoryId), fn ($q) => $q->where('section_id', $sectionId))
            ->delete();

        return back()->with('success', 'Own columns removed – inherited columns are used.');
    }

    /** On / off for the whole feature (off = the list works as before layouts). */
    public function toggle(Request $request): RedirectResponse
    {
        $on = $request->validate(['enabled' => ['required', 'boolean']])['enabled'];
        Settings::put('inventory', ListLayouts::SETTING, (bool) $on, (int) $request->user()->id);

        return back()->with('success', $on ? 'Column layouts switched on.' : 'Column layouts switched off – the list shows the default columns.');
    }

    /** @return array{0: int, 1: ?int, 2: string} section id, category id (null = the section itself), view */
    private function scope(Request $request): array
    {
        $f = $request->validate([
            'section' => ['required', 'integer', Rule::exists('inv_sections', 'id')],
            'category' => ['nullable', 'integer'],
            'view' => ['required', Rule::in(ListLayouts::VIEWS)],
        ]);
        $categoryId = ! empty($f['category']) ? (int) $f['category'] : null;
        if ($categoryId !== null && ! DB::table('inv_categories')->where('id', $categoryId)->where('section_id', $f['section'])->whereNull('deleted_at')->exists()) {
            throw ValidationException::withMessages(['category' => 'Category not found in this section.']);
        }

        return [(int) $f['section'], $categoryId, (string) $f['view']];
    }

    /**
     * @param list<object> $rows
     * @return list<object> parents before children, with "level"
     */
    private function tree(array $rows): array
    {
        usort($rows, fn ($a, $b) => [$a->sort, $a->name] <=> [$b->sort, $b->name]);
        $children = [];
        foreach ($rows as $row) {
            $children[$row->parent_id ?? 0][] = $row;
        }
        $out = [];
        $walk = function (int $parent, int $level) use (&$walk, &$out, $children): void {
            foreach ($children[$parent] ?? [] as $row) {
                $row->level = $level;
                $out[] = $row;
                $walk((int) $row->id, $level + 1);
            }
        };
        $walk(0, 0);

        return $out;
    }
}
