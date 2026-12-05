<?php

declare(strict_types=1);

namespace Modules\Inventory\Services;

use Illuminate\Support\Facades\DB;
use Modules\Inventory\Support\ItemFields;

/**
 * Everything that depends on the category of an item:
 *  - technical attributes (section + all ancestor categories + own),
 *  - visibility of built-in fields (field layouts, inherited the same way),
 *  - the name template and label template (nearest one up the tree).
 */
final class CategorySchema
{
    /** @return array{category: object, ancestors: list<object>, attributes: list<array<string, mixed>>, hidden: list<string>, name_template: ?string, label_template_id: ?int, smd_packing_type_id: ?int} */
    public function for(int $categoryId): array
    {
        $category = DB::table('inv_categories')->where('id', $categoryId)->first();
        abort_if($category === null, 404);

        $ancestors = DB::table('inv_categories')
            ->whereRaw('path @> ?::ltree', [$category->path])
            ->orderBy('depth')
            ->get(['id', 'name', 'name_template', 'label_template_id', 'smd_packing_type_id', 'depth'])
            ->all();

        $categoryIds = array_map(fn ($c) => $c->id, $ancestors);

        $assignments = DB::table('inv_attribute_assignments as a')
            ->join('inv_attribute_definitions as d', 'd.id', '=', 'a.attribute_id')
            ->leftJoin('inv_categories as c', 'c.id', '=', 'a.category_id')
            ->where(fn ($q) => $q->where('a.section_id', $category->section_id)->orWhereIn('a.category_id', $categoryIds))
            ->orderByRaw('COALESCE(c.depth, 0)')->orderBy('a.sort')
            ->get([
                'd.id', 'd.code', 'd.name', 'd.data_type', 'd.unit', 'd.show_unit_in_name', 'd.description', 'd.is_active',
                'a.is_required', 'a.is_filter', 'a.show_in_list',
            ]);

        $options = DB::table('inv_attribute_options')
            ->whereIn('attribute_id', $assignments->pluck('id')->all() ?: [0])
            ->orderBy('sort')->orderBy('value')
            ->get(['id', 'attribute_id', 'value', 'is_active'])
            ->groupBy('attribute_id');

        $attributes = [];
        foreach ($assignments as $a) {
            if (isset($attributes[$a->id])) {
                // assigned on several levels: required if any level says so
                $attributes[$a->id]['is_required'] = $attributes[$a->id]['is_required'] || $a->is_required;
                continue;
            }
            $attributes[$a->id] = (array) $a + [
                'options' => ($options[$a->id] ?? collect())->map(fn ($o) => ['id' => $o->id, 'value' => $o->value, 'is_active' => $o->is_active])->values()->all(),
            ];
        }

        // field layouts: section first, then categories from the root down; later levels win
        $layouts = DB::table('inv_field_layouts')
            ->where('section_id', $category->section_id)
            ->orWhereIn('category_id', $categoryIds)
            ->get(['section_id', 'category_id', 'fields']);
        $merged = [];
        $ordered = $layouts->sortBy(fn ($l) => $l->section_id ? -1 : array_search($l->category_id, $categoryIds, true));
        foreach ($ordered as $layout) {
            foreach (json_decode((string) $layout->fields, true) ?: [] as $field => $conf) {
                $merged[$field] = array_merge($merged[$field] ?? [], (array) $conf);
            }
        }
        $hidden = [];
        foreach ($merged as $field => $conf) {
            if (($conf['visible'] ?? true) === false && ! in_array($field, ItemFields::ALWAYS_VISIBLE, true)) {
                $hidden[] = $field;
            }
        }

        $nameTemplate = null;
        $labelTemplate = null;
        $smdPacking = null;
        foreach (array_reverse($ancestors) as $c) {
            $nameTemplate ??= $c->name_template;
            $labelTemplate ??= $c->label_template_id;
            $smdPacking ??= $c->smd_packing_type_id;
        }

        return [
            'category' => $category,
            'ancestors' => $ancestors,
            'attributes' => array_values($attributes),
            'hidden' => $hidden,
            'name_template' => $nameTemplate,
            'label_template_id' => $labelTemplate,
            'smd_packing_type_id' => $smdPacking,
        ];
    }
}
