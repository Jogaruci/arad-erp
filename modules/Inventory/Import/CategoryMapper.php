<?php

declare(strict_types=1);

namespace Modules\Inventory\Import;

use Illuminate\Support\Facades\DB;

/**
 * Suggests where each category of the old system goes in the new tree.
 * The suggestion is only a starting point: the import screen lets you change every row.
 *
 * Mapping format (per old category name):
 *   ['category_id' => 12]                                  existing category
 *   ['create' => ['name' => 'LEDs', 'parent_id' => 1]]     new category under a parent
 */
final class CategoryMapper
{
    /** Key used for items that are not in the stock report (no category in the old system). */
    public const NONE = '(not in stock report)';

    /** old category => existing category name (as created by the seeder) */
    private const EXISTING = [
        'resistors' => 'Resistors',
        'capacitors' => 'Capacitors',
        'electrolytic capacitors' => 'Capacitors',
        'integrated circuits ic' => 'Integrated Circuits',
        'diodes' => 'Diodes',
        'zener diodes' => 'Diodes',
        'tvs diodes' => 'Diodes',
        'body' => 'Enclosures',
        'nut bolt screw washer' => 'Screws',
        'studs and spacers' => 'Mounts',
        'fitting accessories' => 'Mounts',
        'mechanical parts' => 'Mechanical Parts',
        'other mechanical' => 'Mechanical Parts',
        'stickers' => 'Labels',
        'packing material' => 'Packaging',
        'atreyo board' => 'Boards',
        'atreyo final products' => 'Products',
        'accessories' => 'Accessories',
        'machine - equipment' => 'Machines',
        'office equipment' => 'Other Equipment',
        'tools - others' => 'Other Equipment',
        'capex' => 'Other Equipment',
    ];

    /**
     * @param array<string, int> $counts old category => number of items
     * @return array<string, array<string, mixed>>
     */
    public static function suggest(array $counts): array
    {
        $categories = DB::table('inv_categories')->whereNull('deleted_at')->get(['id', 'name', 'parent_id']);
        $byName = [];
        foreach ($categories as $c) {
            $byName[mb_strtolower($c->name)] ??= (int) $c->id;
        }
        $electronic = $byName['electronic components'] ?? null;
        $componentsSection = DB::table('inv_sections')->where('code', 'components')->value('id');

        $mapping = [];
        foreach (array_keys($counts) as $legacy) {
            $key = mb_strtolower(preg_replace('/\s+/', ' ', trim($legacy)) ?? $legacy);

            if ($legacy === self::NONE) {
                $mapping[$legacy] = ['create' => ['name' => 'Unsorted (import)', 'parent_id' => null, 'section_id' => $componentsSection]];
            } elseif (isset(self::EXISTING[$key], $byName[mb_strtolower(self::EXISTING[$key])])) {
                $mapping[$legacy] = ['category_id' => $byName[mb_strtolower(self::EXISTING[$key])]];
            } elseif (isset($byName[$key])) {
                $mapping[$legacy] = ['category_id' => $byName[$key]];
            } else {
                $mapping[$legacy] = ['create' => ['name' => trim(preg_replace('/\s+/', ' ', $legacy) ?? $legacy), 'parent_id' => $electronic, 'section_id' => $componentsSection]];
            }
        }

        return $mapping;
    }

    /**
     * Turns a mapping into category ids, creating the new categories.
     * Must run inside the import transaction.
     *
     * @param array<string, array<string, mixed>> $mapping
     * @return array<string, int> old category => category id
     */
    public static function resolve(array $mapping): array
    {
        $ids = [];
        foreach ($mapping as $legacy => $target) {
            if (! empty($target['category_id'])) {
                $ids[$legacy] = (int) $target['category_id'];
                continue;
            }

            $create = $target['create'] ?? [];
            $name = trim((string) ($create['name'] ?? $legacy)) ?: 'Unsorted (import)';
            $parentId = ! empty($create['parent_id']) ? (int) $create['parent_id'] : null;
            $sectionId = $parentId
                ? (int) DB::table('inv_categories')->where('id', $parentId)->value('section_id')
                : (int) ($create['section_id'] ?? DB::table('inv_sections')->orderBy('sort')->value('id'));

            $existing = DB::table('inv_categories')
                ->where('section_id', $sectionId)->where('parent_id', $parentId)->whereNull('deleted_at')
                ->whereRaw('lower(name) = lower(?)', [$name])->value('id');

            $ids[$legacy] = (int) ($existing ?? DB::table('inv_categories')->insertGetId([
                'section_id' => $sectionId,
                'parent_id' => $parentId,
                'name' => $name,
                'sort' => 500,
                'path' => '0',
                'depth' => 0,
            ]));
        }

        return $ids;
    }
}
