<?php

declare(strict_types=1);

namespace Modules\Inventory\Http\Controllers\Settings;

use App\Core\Http\Concerns\HandlesDatabaseWrites;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Category tree of one section, name templates, label templates and the
 * technical attributes assigned to each category (inherited down the tree).
 */
final class CategoryController extends Controller
{
    use HandlesDatabaseWrites;

    /** Built-in fields usable in name templates besides attribute codes. */
    public const TEMPLATE_FIELDS = ['part_number', 'manufacturer', 'package', 'mounting', 'packing'];

    public function index(Request $request): Response
    {
        $sections = DB::table('inv_sections')->whereNull('deleted_at')->orderBy('sort')->orderBy('name')
            ->get(['id', 'name', 'icon_svg', 'is_active']);

        $sectionId = (int) $request->query('section', (string) ($sections->first()->id ?? 0));
        $section = $sections->firstWhere('id', $sectionId) ?? $sections->first();

        $categories = [];
        $assignments = collect();
        if ($section !== null) {
            $rows = DB::table('inv_categories as c')
                ->where('c.section_id', $section->id)->whereNull('c.deleted_at')
                ->orderBy('c.sort')->orderBy('c.name')
                ->get([
                    'c.id', 'c.parent_id', 'c.name', 'c.depth', 'c.sort', 'c.name_template',
                    'c.label_template_id', 'c.smd_packing_type_id', 'c.is_active', 'c.version',
                    DB::raw('(SELECT count(*) FROM inv_items i WHERE i.category_id = c.id AND i.deleted_at IS NULL) AS items_count'),
                    ...(self::hasCatalog() ? [
                        'c.catalog_allowed',
                        // allowed because a parent category allows it
                        DB::raw('EXISTS (SELECT 1 FROM inv_categories p WHERE p.catalog_allowed AND p.deleted_at IS NULL AND p.path @> c.path AND p.id <> c.id) AS catalog_inherited'),
                        // products of this category and its subcategories in the catalog
                        DB::raw('(SELECT count(*) FROM inv_items i JOIN inv_categories x ON x.id = i.category_id
                                   WHERE x.path <@ c.path AND i.in_catalog AND i.deleted_at IS NULL) AS catalog_count'),
                    ] : []),
                ]);
            $categories = $this->flattenTree($rows->all());

            $assignments = DB::table('inv_attribute_assignments as a')
                ->join('inv_attribute_definitions as d', 'd.id', '=', 'a.attribute_id')
                ->leftJoin('inv_categories as c', 'c.id', '=', 'a.category_id')
                ->where(fn ($q) => $q->where('a.section_id', $section->id)->orWhere('c.section_id', $section->id))
                ->orderBy('a.sort')->orderBy('d.name')
                ->get([
                    'a.id', 'a.section_id', 'a.category_id', 'a.attribute_id', 'a.is_required', 'a.is_filter',
                    'a.show_in_list', 'a.sort', 'd.code', 'd.name', 'd.data_type', 'd.unit',
                ]);
        }

        return Inertia::render('inventory/settings/Categories', [
            'sections' => $sections,
            'section' => $section,
            'categories' => $categories,
            'assignments' => $assignments,
            'attributes' => DB::table('inv_attribute_definitions')->where('is_active', true)->orderBy('name')
                ->get(['id', 'code', 'name', 'data_type', 'unit']),
            'labelTemplates' => DB::table('inv_label_templates')->orderBy('name')->get(['id', 'name', 'is_default']),
            'packingTypes' => DB::table('inv_packing_types')->where('is_active', true)->orderBy('sort')->get(['id', 'name']),
            'templateFields' => self::TEMPLATE_FIELDS,
            'catalog' => self::hasCatalog() ? ['manage' => $request->user()->can('sales.catalog.manage')] : null,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validated($request, null);

        $id = $this->guardWrite(fn () => DB::table('inv_categories')->insertGetId($data + ['path' => '0', 'depth' => 0]));

        return to_route('inventory.settings.categories.index', ['section' => $data['section_id'], 'category' => $id])
            ->with('success', "Category {$data['name']} created.");
    }

    public function update(Request $request, int $category): RedirectResponse
    {
        $current = DB::table('inv_categories')->where('id', $category)->whereNull('deleted_at')->first();
        abort_if($current === null, 404);

        $data = $this->validated($request, $current);
        $version = (int) $request->validate(['version' => ['required', 'integer']])['version'];

        $this->guardWrite(fn () => $this->updateVersioned('inv_categories', $category, $version, $data));

        return back()->with('success', 'Category saved.');
    }

    /**
     * Delete a category with its subcategories. Items in them (also deleted ones, which still
     * point to the category) are moved to "Unsorted" of the same section - after a confirmation.
     */
    public function destroy(Request $request, int $category): RedirectResponse
    {
        $cat = DB::table('inv_categories')->where('id', $category)->whereNull('deleted_at')->first(['id', 'name', 'path', 'section_id', 'parent_id']);
        abort_if($cat === null, 404);
        $subtree = DB::table('inv_categories')->whereRaw('path <@ ?::ltree', [$cat->path])->pluck('id')->all();
        $items = DB::table('inv_items')->whereIn('category_id', $subtree)->count();
        $active = DB::table('inv_items')->whereIn('category_id', $subtree)->whereNull('deleted_at')->count();
        $subs = count($subtree) - 1;

        if (($items > 0 || $subs > 0) && ! $request->boolean('move')) {
            throw ValidationException::withMessages(['general' => "\"{$cat->name}\" contains {$active} items" . ($subs ? " and {$subs} subcategories" : '')
                . '. Confirm to move the items to "Unsorted".']);
        }
        if ($cat->parent_id === null && strcasecmp($cat->name, 'Unsorted') === 0 && $items > 0) {
            throw ValidationException::withMessages(['general' => '"Unsorted" still contains items. Move them to their categories first.']);
        }

        $moved = $this->guardWrite(function () use ($cat, $subtree, $items): int {
            if ($items > 0) {
                $unsorted = DB::table('inv_categories')->where('section_id', $cat->section_id)->whereNull('parent_id')
                    ->whereNull('deleted_at')->whereRaw('lower(name) = ?', ['unsorted'])->value('id')
                    ?? DB::table('inv_categories')->insertGetId(['section_id' => $cat->section_id, 'name' => 'Unsorted', 'sort' => 9999]);
                DB::table('inv_items')->whereIn('category_id', $subtree)->update(['category_id' => $unsorted, 'updated_at' => now()]);
            }
            // children first is not needed: soft delete keeps the tree
            DB::table('inv_categories')->whereIn('id', $subtree)->update(['deleted_at' => now(), 'updated_at' => now()]);

            return $items;
        });

        return back()->with('success', "Category \"{$cat->name}\" deleted" . ($moved ? ", {$moved} items moved to \"Unsorted\"." : '.'));
    }

    // ------------------------------------------------------------------

    /** @return array<string, mixed> */
    private function validated(Request $request, ?object $current): array
    {
        $sectionId = $current->section_id ?? (int) $request->input('section_id');

        $data = $request->validate([
            'section_id' => $current ? ['nullable'] : ['required', 'integer', Rule::exists('inv_sections', 'id')->whereNull('deleted_at')],
            'parent_id' => [
                'nullable', 'integer',
                Rule::exists('inv_categories', 'id')->where('section_id', $sectionId)->whereNull('deleted_at'),
                Rule::notIn($current ? [$current->id] : []),
            ],
            'name' => ['required', 'string', 'max:100'],
            'sort' => ['required', 'integer', 'min:0', 'max:100000'],
            'name_template' => ['nullable', 'string', 'max:300'],
            'label_template_id' => ['nullable', 'integer', Rule::exists('inv_label_templates', 'id')],
            'smd_packing_type_id' => ['nullable', 'integer', Rule::exists('inv_packing_types', 'id')],
            'is_active' => ['required', 'boolean'],
            'catalog_allowed' => ['nullable', 'boolean'],
        ], [
            'parent_id.exists' => 'The parent category must belong to the same section.',
            'parent_id.not_in' => 'A category cannot be its own parent.',
        ]);

        $this->checkTemplate($data['name_template'] ?? null);

        if ($current) {
            unset($data['section_id']); // section follows the parent (database trigger)
        } else {
            $data['section_id'] = $sectionId;
        }
        $data['name_template'] = ($data['name_template'] ?? '') === '' ? null : trim($data['name_template']);
        // Products Catalog (Sales): only with the permission
        if (! array_key_exists('catalog_allowed', $data) || $data['catalog_allowed'] === null || ! self::hasCatalog() || ! $request->user()->can('sales.catalog.manage')) {
            unset($data['catalog_allowed']);
        }

        return $data;
    }

    private static function hasCatalog(): bool
    {
        static $has = null;

        return $has ??= (bool) DB::selectOne("SELECT to_regclass('sal_catalog_categories') IS NOT NULL AS ok")->ok;
    }

    private function checkTemplate(?string $template): void
    {
        if ($template === null || trim($template) === '') {
            return;
        }

        preg_match_all('/\{([^}]*)\}/', $template, $m);
        $known = array_merge(
            self::TEMPLATE_FIELDS,
            DB::table('inv_attribute_definitions')->pluck('code')->all()
        );
        $unknown = array_diff($m[1], $known);

        if ($unknown !== []) {
            throw ValidationException::withMessages([
                'name_template' => 'Unknown placeholder(s): {' . implode('}, {', $unknown) . '}. Use attribute codes or: '
                    . implode(', ', self::TEMPLATE_FIELDS) . '.',
            ]);
        }
    }

    /**
     * Orders categories as a tree (parents before children, siblings by sort/name).
     *
     * @param list<object> $rows
     * @return list<object>
     */
    private function flattenTree(array $rows): array
    {
        $children = [];
        foreach ($rows as $row) {
            $children[$row->parent_id ?? 0][] = $row;
        }

        $result = [];
        $walk = function (int $parentId, int $level) use (&$walk, &$result, $children): void {
            foreach ($children[$parentId] ?? [] as $row) {
                $row->level = $level;
                $row->children_count = count($children[$row->id] ?? []);
                $result[] = $row;
                $walk((int) $row->id, $level + 1);
            }
        };
        $walk(0, 0);

        return $result;
    }
}
