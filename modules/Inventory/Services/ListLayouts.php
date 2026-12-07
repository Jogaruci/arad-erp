<?php

declare(strict_types=1);

namespace Modules\Inventory\Services;

use App\Core\Support\Settings;
use Illuminate\Support\Facades\DB;
use Modules\Inventory\Support\ItemFields;

/**
 * Columns of the item list per section / category, for the normal view ("list")
 * and the "Edit" view (parameters to fill in, editable in the cell).
 *
 * Code and Name are always shown. A category without its own layout uses the
 * layout of the nearest parent category, then of the section, then the built-in
 * default (= the columns the list had before layouts existed).
 * Switched off in Inventory Settings -> List layouts: the list works as before.
 */
final class ListLayouts
{
    public const SETTING = 'list.layouts_enabled';

    public const VIEWS = ['list', 'edit'];

    /** column key => [label, inv_items column edited in the cell (null = read only), edit type] */
    public const FIELDS = [
        'part_number' => ['Part No.', 'part_number', 'text'],
        'category' => ['Category', null, null],
        'manufacturer' => ['Manufacturer', 'manufacturer_id', 'select'],
        'package' => ['Package', 'package_id', 'select'],
        'mounting' => ['Mounting', 'mounting_type_id', 'select'],
        'packing' => ['Packing', 'packing_type_id', 'select'],
        'pack_quantity' => ['Qty / package', 'pack_quantity', 'number'],
        'rohs' => ['RoHS', 'rohs', 'select'],
        'msl' => ['MSL', 'msl', 'select'],
        'lifecycle' => ['Lifecycle', 'lifecycle', 'select'],
        'stock' => ['Stock', null, null],
        'min_stock' => ['Min. stock', 'min_stock', 'number'],
        'unit' => ['Unit', null, null],
        'status' => ['Status', null, null],
        'hs_code' => ['HS code', 'hs_code', 'text'],
        'country_of_origin' => ['Country of origin', 'country_of_origin', 'text'],
        'datasheet_url' => ['Datasheet URL', 'datasheet_url', 'text'],
        'description' => ['Description', 'description', 'text'],
        'image' => ['Image', null, null],
    ];

    /** dictionary of the select fields */
    private const DICTIONARIES = [
        'manufacturer_id' => 'inv_manufacturers',
        'package_id' => 'inv_packages',
        'mounting_type_id' => 'inv_mounting_types',
        'packing_type_id' => 'inv_packing_types',
    ];

    public function enabled(): bool
    {
        return (bool) Settings::get('inventory', self::SETTING, true);
    }

    /**
     * Columns for the list: own layout of the category or the nearest one up the tree, then the section, then the default.
     *
     * @return array{columns: list<string>, source: array{type: string, id: ?int, name: string}}
     */
    public function resolve(int $sectionId, ?int $categoryId, string $view): array
    {
        if ($categoryId) {
            $own = $this->categoryLayout($categoryId, $view);
            if ($own !== null) {
                return $own;
            }
        }
        $row = DB::table('inv_list_layouts')->where('section_id', $sectionId)->where('view', $view)->first(['columns']);
        $sectionName = (string) DB::table('inv_sections')->where('id', $sectionId)->value('name');
        if ($row !== null) {
            return ['columns' => (array) json_decode((string) $row->columns, true), 'source' => ['type' => 'section', 'id' => $sectionId, 'name' => $sectionName]];
        }

        return ['columns' => $this->defaultColumns($sectionId, $categoryId, $view), 'source' => ['type' => 'default', 'id' => null, 'name' => 'Default']];
    }

    /** @return array{columns: list<string>, source: array{type: string, id: int, name: string}}|null */
    public function categoryLayout(int $categoryId, string $view): ?array
    {
        $row = DB::table('inv_list_layouts as l')
            ->join('inv_categories as c', 'c.id', '=', 'l.category_id')
            ->whereRaw('c.path @> (SELECT path FROM inv_categories WHERE id = ?)', [$categoryId])
            ->where('l.view', $view)
            ->orderByDesc('c.depth')
            ->first(['l.columns', 'c.id', 'c.name']);

        return $row === null ? null : [
            'columns' => (array) json_decode((string) $row->columns, true),
            'source' => ['type' => 'category', 'id' => (int) $row->id, 'name' => (string) $row->name],
        ];
    }

    /**
     * Built-in default. List: Part No., Category, the section's attribute columns ("List column" ticked, up to 6),
     * the extra columns from Settings, Image. Edit: Part No., Manufacturer, Package and the attributes of the scope.
     *
     * @return list<string>
     */
    public function defaultColumns(int $sectionId, ?int $categoryId, string $view): array
    {
        if ($view === 'edit') {
            $attrs = array_slice($this->attributesInScope($sectionId, $categoryId, false), 0, 15);

            return array_merge(['part_number', 'manufacturer', 'package'], array_map(fn ($a) => 'a_' . $a['id'], $attrs));
        }
        $attrs = DB::table('inv_attribute_assignments as a')
            ->join('inv_attribute_definitions as d', 'd.id', '=', 'a.attribute_id')
            ->leftJoin('inv_categories as c', 'c.id', '=', 'a.category_id')
            ->where('a.show_in_list', true)
            ->where(fn ($q) => $q->where('a.section_id', $sectionId)->orWhere('c.section_id', $sectionId))
            ->groupBy('d.id')->orderByRaw('min(a.sort)')->limit(6)->pluck('d.id')
            ->map(fn ($id) => 'a_' . (int) $id)->all();

        $value = Settings::get('inventory', 'list.extra_columns', []);
        $extra = array_values(array_intersect((array) $value, array_keys(ItemFields::LIST_COLUMNS)));

        return array_merge(['part_number', 'category'], $attrs, $extra, ['image']);
    }

    /**
     * Attributes that can be columns: for a section all attributes used in it; for a category the attributes
     * of the section, its parents, itself and (with $withChildren) its subcategories.
     *
     * @return list<array{id: int, name: string, unit: ?string, data_type: string, where: string}>
     */
    public function attributesInScope(int $sectionId, ?int $categoryId, bool $withChildren = true): array
    {
        $q = DB::table('inv_attribute_assignments as a')
            ->join('inv_attribute_definitions as d', 'd.id', '=', 'a.attribute_id')
            ->leftJoin('inv_categories as c', 'c.id', '=', 'a.category_id');
        if ($categoryId) {
            $path = (string) DB::table('inv_categories')->where('id', $categoryId)->value('path');
            $q->where(function ($w) use ($sectionId, $path, $withChildren): void {
                $w->where('a.section_id', $sectionId)->orWhereRaw('c.path @> ?::ltree', [$path]);
                if ($withChildren) {
                    $w->orWhereRaw('c.path <@ ?::ltree', [$path]);
                }
            });
        } else {
            $q->where(fn ($w) => $w->where('a.section_id', $sectionId)->orWhere('c.section_id', $sectionId));
        }

        return $q->whereNull('c.deleted_at')
            ->groupBy('d.id', 'd.name', 'd.unit', 'd.data_type')
            ->orderByRaw('min(COALESCE(c.depth, -1))')->orderByRaw('min(a.sort)')->orderBy('d.name')
            ->get(['d.id', 'd.name', 'd.unit', 'd.data_type', DB::raw("string_agg(DISTINCT COALESCE(c.name, '(section)'), ', ') AS used_in")])
            ->map(fn ($r) => ['id' => (int) $r->id, 'name' => (string) $r->name, 'unit' => $r->unit, 'data_type' => (string) $r->data_type, 'where' => (string) $r->used_in])
            ->all();
    }

    /**
     * Column descriptions for the page: label, kind, and for the Edit view how the cell is edited.
     *
     * @param list<string> $keys
     * @return list<array<string, mixed>>
     */
    public function describe(array $keys, bool $editable): array
    {
        $attrIds = [];
        foreach ($keys as $k) {
            if (preg_match('/^a_(\d+)$/', (string) $k, $m)) {
                $attrIds[] = (int) $m[1];
            }
        }
        $defs = DB::table('inv_attribute_definitions')->whereIn('id', $attrIds ?: [0])->get(['id', 'name', 'unit', 'data_type'])->keyBy('id');
        $options = DB::table('inv_attribute_options')->whereIn('attribute_id', $attrIds ?: [0])->where('is_active', true)
            ->orderBy('sort')->orderBy('value')->get(['id', 'attribute_id', 'value'])->groupBy('attribute_id');

        $out = [];
        $seen = [];
        foreach ($keys as $k) {
            $k = (string) $k;
            if (isset($seen[$k])) {
                continue;
            }
            $seen[$k] = true;
            if (preg_match('/^a_(\d+)$/', $k, $m)) {
                $d = $defs[(int) $m[1]] ?? null;
                if ($d === null) {
                    continue;   // attribute deleted
                }
                $col = ['key' => $k, 'label' => $d->name, 'kind' => 'attr', 'unit' => $d->unit, 'edit' => null];
                if ($editable) {
                    $col['edit'] = match ($d->data_type) {
                        'option' => ['type' => 'select', 'options' => ($options[$d->id] ?? collect())->map(fn ($o) => ['value' => (string) $o->id, 'label' => $o->value])->values()->all()],
                        'boolean' => ['type' => 'select', 'options' => [['value' => '1', 'label' => 'Yes'], ['value' => '0', 'label' => 'No']]],
                        'tristate' => ['type' => 'select', 'options' => [['value' => '1', 'label' => 'Yes'], ['value' => '0', 'label' => 'No']]],
                        'date' => ['type' => 'date'],
                        default => ['type' => 'text', 'placeholder' => $d->data_type === 'quantity' ? '10k, 100n, 4k7' : null],
                    };
                }
                $out[] = $col;
                continue;
            }
            if (! isset(self::FIELDS[$k])) {
                continue;
            }
            [$label, $field, $type] = self::FIELDS[$k];
            $col = ['key' => $k, 'label' => $label, 'kind' => 'field', 'edit' => null];
            if ($editable && $field !== null) {
                $col['edit'] = ['type' => $type, 'field' => $field] + ($type === 'select' ? ['options' => $this->fieldOptions($field)] : []);
            }
            $out[] = $col;
        }

        return $out;
    }

    /** @return list<array{value: string, label: string}> */
    public function fieldOptions(string $field): array
    {
        if (isset(self::DICTIONARIES[$field])) {
            return DB::table(self::DICTIONARIES[$field])->where('is_active', true)->orderBy('name')->get(['id', 'name'])
                ->map(fn ($r) => ['value' => (string) $r->id, 'label' => (string) $r->name])->all();
        }
        $choices = ItemFields::CHOICES[$field] ?? [];

        return array_map(fn ($v, $l) => ['value' => (string) $v, 'label' => (string) $l], array_keys($choices), $choices);
    }

    /** All columns that can be chosen for a scope (Settings page). @return list<array<string, mixed>> */
    public function available(int $sectionId, ?int $categoryId): array
    {
        $out = [];
        foreach (self::FIELDS as $key => [$label, $field]) {
            $out[] = ['key' => $key, 'label' => $label, 'group' => 'Fields', 'editable' => $field !== null];
        }
        foreach ($this->attributesInScope($sectionId, $categoryId) as $a) {
            $out[] = ['key' => 'a_' . $a['id'], 'label' => $a['name'] . ($a['unit'] ? " ({$a['unit']})" : ''), 'group' => 'Parameters', 'editable' => true, 'where' => $a['where']];
        }

        return $out;
    }

    /**
     * The category whose layout fits the shown items: the deepest category that contains all of them
     * (one category -> that one; Ceramic + Electrolytic -> Capacitors). Null = several top categories.
     *
     * @param list<string> $paths ltree paths ("3.17.42") of the categories of the found items
     */
    public static function commonCategory(array $paths): ?int
    {
        $common = null;
        foreach ($paths as $p) {
            $labels = explode('.', (string) $p);
            if ($common === null) {
                $common = $labels;
                continue;
            }
            $n = 0;
            while ($n < count($common) && $n < count($labels) && $common[$n] === $labels[$n]) {
                $n++;
            }
            $common = array_slice($common, 0, $n);
            if ($common === []) {
                return null;
            }
        }

        return $common ? (int) end($common) : null;
    }
}
