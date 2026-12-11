<?php

declare(strict_types=1);

namespace Modules\Inventory\Http\Controllers;

use App\Core\Http\Concerns\HandlesDatabaseWrites;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Inventory\Services\CategorySchema;
use Modules\Inventory\Services\ItemAttributes;
use Modules\Inventory\Services\ItemImages;
use Modules\Inventory\Services\ListLayouts;
use Modules\Inventory\Support\ItemFields;

/**
 * Inventory items: list page, search API, attribute window, create / edit / archive.
 */
final class ItemController extends Controller
{
    use HandlesDatabaseWrites;

    private const PAGE_SIZE = 50;

    public function __construct(
        private readonly CategorySchema $schemas,
        private readonly ItemAttributes $values,
        private readonly ItemImages $images,
        private readonly ListLayouts $layouts,
    ) {
    }

    // ------------------------------------------------------------------ list

    public function index(Request $request): Response
    {
        $sections = DB::table('inv_sections')->whereNull('deleted_at')->where('is_active', true)
            ->orderBy('sort')->orderBy('name')->get(['id', 'code', 'name', 'icon_svg']);

        $categories = DB::table('inv_categories')->whereNull('deleted_at')
            ->orderBy('section_id')->orderBy('path')->get(['id', 'section_id', 'parent_id', 'name', 'sort', 'depth']);

        $preferences = DB::table('user_preferences')
            ->where('user_id', $request->user()->id)->where('key', 'inventory.list')->value('value');

        return Inertia::render('inventory/Index', [
            'sections' => $sections,
            'categories' => $this->orderTree($categories->all()),
            'manufacturers' => DB::table('inv_manufacturers')->where('is_active', true)->orderBy('name')->get(['id', 'name']),
            'packages' => DB::table('inv_packages')->where('is_active', true)->orderBy('sort')->orderBy('name')->get(['id', 'name']),
            // which packages the items of each category use: the Category and Package filters narrow each other
            'categoryPackages' => DB::table('inv_items')->whereNull('deleted_at')->whereNotNull('package_id')
                ->selectRaw('category_id, array_agg(DISTINCT package_id ORDER BY package_id) AS ids')->groupBy('category_id')->get()
                ->mapWithKeys(fn ($r) => [(int) $r->category_id => array_map('intval', array_filter(explode(',', trim((string) $r->ids, '{}')), 'strlen'))])->all(),
            'preferences' => $preferences ? json_decode((string) $preferences, true) : null,
            // "Edit" view switch (top right): only with layouts on and the right to edit items
            'editView' => $this->layouts->enabled() && $request->user()->can('inventory.item.edit'),
        ]);
    }

    /** JSON search used by the list (no page reload). */
    public function search(Request $request): JsonResponse
    {
        $f = $request->validate([
            'section' => ['required', 'integer'],
            'q' => ['nullable', 'string', 'max:200'],
            'manufacturer' => ['nullable', 'integer'],
            'category' => ['nullable', 'integer'],
            'package' => ['nullable', 'integer'],
            'inactive' => ['nullable', 'boolean'],
            'sort' => ['nullable', Rule::in(['code', 'name'])],
            'page' => ['nullable', 'integer', 'min:1', 'max:10000'],
            // back from an item: load the pages that were open (1..pages) in one go
            'pages' => ['nullable', 'integer', 'min:1', 'max:40'],
            'counted' => ['nullable', Rule::in(['never', '30', '90', '180', '365'])],
            'stock_from' => ['nullable', 'numeric', 'min:-999999999', 'max:999999999'],
            'stock_to' => ['nullable', 'numeric', 'min:-999999999', 'max:999999999'],
            'view' => ['nullable', Rule::in(ListLayouts::VIEWS)],
        ]);

        $base = DB::table('inv_items as i')
            ->join('inv_categories as c', 'c.id', '=', 'i.category_id')
            ->whereNull('i.deleted_at');

        $words = preg_split('/\s+/u', trim((string) ($f['q'] ?? '')), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if ($words !== []) {
            $base->whereIn('i.id', function ($sub) use ($words): void {
                $sub->select('item_id')->from('inv_item_search');
                foreach (array_slice($words, 0, 8) as $word) {
                    $like = '%' . addcslashes(mb_strtolower($word), '%_\\') . '%';
                    $sub->whereRaw('search_text LIKE erp_search_normalize(?)', [$like]);
                }
            });
        }
        if (empty($f['inactive'])) {
            $base->where('i.status', 'active');
        }

        // how many hits the text search has in each section (shown on the tabs)
        $sectionCounts = $words === [] ? (object) [] : (clone $base)
            ->selectRaw('i.section_id, count(*) AS n')->groupBy('i.section_id')
            ->get()->pluck('n', 'section_id');

        $query = (clone $base)->where('i.section_id', $f['section']);
        if (! empty($f['manufacturer'])) {
            $query->where('i.manufacturer_id', $f['manufacturer']);
        }
        if (! empty($f['package'])) {
            $query->where('i.package_id', $f['package']);
        }
        if (! empty($f['category'])) {
            $query->whereRaw('c.path <@ (SELECT path FROM inv_categories WHERE id = ?)', [$f['category']]);
        }
        if (! empty($f['counted'])) {
            // "not counted": never, or not in the last N days
            $since = $f['counted'] === 'never' ? null : now()->subDays((int) $f['counted']);
            $query->whereNotExists(function ($sub) use ($since): void {
                $sub->selectRaw('1')->from('inv_stock_counts as sc')->whereColumn('sc.item_id', 'i.id');
                if ($since !== null) {
                    $sub->where('sc.counted_at', '>=', $since);
                }
            });
        }

        // stock total from – to (both included; 0 – 0 = no stock). Items without any stock row count as 0.
        $from = isset($f['stock_from']) && $f['stock_from'] !== '' ? (float) $f['stock_from'] : null;
        $to = isset($f['stock_to']) && $f['stock_to'] !== '' ? (float) $f['stock_to'] : null;
        if (($from !== null || $to !== null) && $request->user()->can('inventory.stock.view')) {
            if ($from !== null && $to !== null && $from > $to) {
                [$from, $to] = [$to, $from];
            }
            $stockSql = '(SELECT COALESCE(sum(sl.quantity), 0) FROM inv_stock_levels sl WHERE sl.item_id = i.id)';
            if ($from !== null) {
                $query->whereRaw("{$stockSql} >= ?", [$from]);
            }
            if ($to !== null) {
                $query->whereRaw("{$stockSql} <= ?", [$to]);
            }
        }

        $total = (clone $query)->count();

        // columns: layout of the category of the found items (or the filter), else of the section
        $view = ($f['view'] ?? 'list') === 'edit' && $request->user()->can('inventory.item.edit') ? 'edit' : 'list';
        $layoutsOn = $this->layouts->enabled();
        if (! $layoutsOn) {
            $view = 'list';
        }
        $layoutCategory = null;
        if ($layoutsOn) {
            $paths = (clone $query)->distinct()->pluck('c.path')->map(fn ($p) => (string) $p)->all();
            $layoutCategory = $paths !== [] ? ListLayouts::commonCategory($paths) : (! empty($f['category']) ? (int) $f['category'] : null);
            $resolved = $this->layouts->resolve((int) $f['section'], $layoutCategory, $view);
        } else {
            $resolved = ['columns' => $this->layouts->defaultColumns((int) $f['section'], null, 'list'), 'source' => ['type' => 'default', 'id' => null, 'name' => 'Default']];
        }
        $columns = $this->layouts->describe($resolved['columns'], $view === 'edit');
        $keys = array_column($columns, 'key');
        $page = (int) ($f['page'] ?? 1);
        $pages = isset($f['pages']) ? (int) $f['pages'] : null;

        $query->leftJoin('inv_manufacturers as m', 'm.id', '=', 'i.manufacturer_id')
            ->leftJoin('inv_packages as p', 'p.id', '=', 'i.package_id')
            ->leftJoin('inv_mounting_types as mt', 'mt.id', '=', 'i.mounting_type_id')
            ->leftJoin('inv_packing_types as pt', 'pt.id', '=', 'i.packing_type_id')
            ->leftJoin('files as fl', 'fl.id', '=', 'i.image_file_id')
            ->select([
                'i.id', 'i.uuid', 'i.code', 'i.name', 'i.part_number', 'i.status', 'i.is_preferred',
                'i.rohs', 'i.min_stock', 'i.unit_code', 'i.lifecycle', 'i.pack_quantity',
                'c.name as category', 'm.name as manufacturer', 'p.name as package',
                'mt.name as mounting', 'pt.name as packing', 'fl.uuid as image_uuid',
                'i.manufacturer_id', 'i.package_id', 'i.mounting_type_id', 'i.packing_type_id', 'i.msl',
            ]);

        // own photo, otherwise the default photo of the package in this category
        $query->selectRaw('inv_default_image_uuid(i.package_id, i.category_id) AS default_image_uuid');

        if (in_array('stock', $keys, true)) {
            $query->selectRaw('(SELECT COALESCE(sum(sl.quantity), 0) FROM inv_stock_levels sl WHERE sl.item_id = i.id) AS stock');
        }
        foreach (['hs_code', 'country_of_origin', 'datasheet_url', 'description'] as $field) {
            if (in_array($field, $keys, true)) {
                $query->addSelect('i.' . $field);
            }
        }
        foreach ($columns as $col) {
            if ($col['kind'] !== 'attr') {
                continue;
            }
            $id = (int) substr($col['key'], 2);
            // the stored value; shown like everywhere else (with its unit: 10kΩ, 1%, 100nF) – see below
            $query->selectRaw(
                '(SELECT json_build_object(\'value_num\', v.value_num, \'value_text\', v.value_text, \'value_bool\', v.value_bool, '
                . '\'value_date\', v.value_date, \'option_id\', v.option_id, \'option\', o.value) FROM inv_item_attribute_values v '
                . 'LEFT JOIN inv_attribute_options o ON o.id = v.option_id '
                . 'WHERE v.item_id = i.id AND v.attribute_id = ?) AS ' . $col['key'],
                [$id]
            );
            if ($view === 'edit') {
                // the parameter does not belong to the category of this item: grey cell, not "missing"
                $query->selectRaw(
                    'NOT EXISTS (SELECT 1 FROM inv_attribute_assignments aa LEFT JOIN inv_categories ac ON ac.id = aa.category_id '
                    . 'WHERE aa.attribute_id = ? AND (aa.section_id = i.section_id OR ac.path @> c.path)) AS ' . $col['key'] . '__na',
                    [$id]
                );
            }
        }

        if (($f['sort'] ?? 'code') === 'name') {
            $query->orderByRaw('lower(i.name)')->orderBy('i.code_number');
        } else {
            $query->orderBy('i.code_number');
        }

        $attrDefs = DB::table('inv_attribute_definitions')
            ->whereIn('id', array_map(fn ($c) => (int) substr($c['key'], 2), array_filter($columns, fn ($c) => $c['kind'] === 'attr')) ?: [0])
            ->get(['id', 'data_type', 'unit'])->keyBy('id');
        if ($pages !== null) {
            $page = $pages;
            $query->limit(self::PAGE_SIZE * $pages)->offset(0);
        } else {
            $query->limit(self::PAGE_SIZE)->offset(($page - 1) * self::PAGE_SIZE);
        }
        $rows = $query->get()
            ->map(function ($row) use ($attrDefs, $view) {
                foreach ($attrDefs as $id => $d) {
                    $key = 'a_' . $id;
                    $value = $row->{$key} !== null ? (object) json_decode((string) $row->{$key}, true) : null;
                    $attr = ['data_type' => $d->data_type, 'unit' => $d->unit];
                    $row->{$key} = $value === null ? null : $this->values->display($attr, $value);
                    if ($view === 'edit') {
                        // what goes into the cell editor: as typed (10k), without the unit
                        $form = $value === null ? '' : $this->values->formValue($attr, $value);
                        $row->{$key . '__edit'} = $d->data_type === 'quantity' && $value !== null ? (string) ($value->value_text ?? $form) : (is_bool($form) ? ($form ? '1' : '0') : (string) $form);
                    }
                }
                $uuid = $row->image_uuid ?? $row->default_image_uuid;
                $row->thumb = $uuid ? route('inventory.files.show', [$uuid, 'thumb']) : null;
                unset($row->image_uuid, $row->default_image_uuid);

                return $row;
            });

        return response()->json([
            'rows' => $rows,
            'total' => $total,
            'page' => $page,
            'pageSize' => self::PAGE_SIZE,
            'columns' => $columns,
            'layout' => [
                'enabled' => $layoutsOn,
                'view' => $view,
                'source' => $resolved['source'],
                'category' => $layoutCategory ? DB::table('inv_categories')->where('id', $layoutCategory)->value('name') : null,
                'category_id' => $layoutCategory,
            ],
            'sectionCounts' => $sectionCounts,
        ]);
    }

    /** Data for the attribute window (right-hand panel). */
    public function show(Request $request, string $uuid): JsonResponse
    {
        $item = $this->findItem($uuid);
        $schema = $this->schemas->for((int) $item->category_id);
        $user = $request->user();

        $dict = fn (string $table, mixed $id) => $id ? DB::table($table)->where('id', $id)->value('name') : null;
        $display = [
            'code' => $item->code,
            'name' => $item->name,
            'description' => $item->description,
            'manufacturer_id' => $dict('inv_manufacturers', $item->manufacturer_id),
            'part_number' => $item->part_number,
            'rohs' => ItemFields::CHOICES['rohs'][$item->rohs] ?? $item->rohs,
            'package_id' => $dict('inv_packages', $item->package_id),
            'mounting_type_id' => $dict('inv_mounting_types', $item->mounting_type_id),
            'packing_type_id' => $dict('inv_packing_types', $item->packing_type_id),
            'pack_quantity' => $this->number($item->pack_quantity),
            'production_moq' => $this->number($item->production_moq),
            'unit_code' => $item->unit_code,
            'status' => ItemFields::CHOICES['status'][$item->status] ?? $item->status,
            'lifecycle' => ItemFields::CHOICES['lifecycle'][$item->lifecycle] ?? $item->lifecycle,
            'msl' => $item->msl,
            'is_esd_sensitive' => $item->is_esd_sensitive ? 'Yes' : 'No',
            'min_stock' => $this->number($item->min_stock),
            'reorder_qty' => $this->number($item->reorder_qty),
            'lead_time_days' => $item->lead_time_days,
            'hs_code' => $item->hs_code,
            'country_of_origin' => $item->country_of_origin,
            'weight_g' => $this->number($item->weight_g),
            'barcode' => $item->barcode,
            'datasheet_url' => $item->datasheet_url,
            'is_assembly' => $item->is_assembly ? 'Yes' : 'No',
            'is_preferred' => $item->is_preferred ? 'Yes' : 'No',
            'comment' => $item->comment,
        ];

        $fields = [];
        foreach (ItemFields::FIELDS as $key => [$label, $type]) {
            if (in_array($key, $schema['hidden'], true) || in_array($key, ['name', 'comment', 'description'], true)) {
                continue;
            }
            $fields[] = ['key' => $key, 'label' => $label, 'value' => $display[$key] ?? null, 'type' => $type];
        }

        $stored = $this->values->load((int) $item->id);
        $attributes = array_map(fn (array $attr) => [
            'name' => $attr['name'],
            'value' => $this->values->display($attr, $stored[(int) $attr['id']] ?? null),
        ], $schema['attributes']);

        $section = DB::table('inv_sections')->where('id', $item->section_id)->first(['name', 'icon_svg']);
        $image = $item->image_file_id ? DB::table('files')->where('id', $item->image_file_id)->value('uuid') : null;
        $imageIsDefault = false;
        if ($image === null && $item->package_id) {
            $image = DB::selectOne('SELECT inv_default_image_uuid(?, ?) AS u', [$item->package_id, $item->category_id])->u;
            $imageIsDefault = $image !== null;
        }

        $result = [
            'item' => [
                'uuid' => $item->uuid,
                'code' => $item->code,
                'name' => $item->name,
                'status' => $item->status,
                'is_preferred' => (bool) $item->is_preferred,
                'description' => $item->description,
                'comment' => $item->comment,
                'image_large' => $image ? route('inventory.files.show', [$image, 'large']) : null,
                'image_is_default' => $imageIsDefault,
                'updated_at' => $item->updated_at,
                'version' => $item->version,
            ],
            'section' => $section,
            'categoryPath' => array_map(fn ($c) => $c->name, $schema['ancestors']),
            'fields' => $fields,
            'attributes' => $attributes,
            'substitutes' => DB::table('inv_item_substitutes_resolved as s')
                ->join('inv_items as i', 'i.id', '=', 's.substitute_id')
                ->where('s.item_id', $item->id)->whereNull('i.deleted_at')
                ->orderByDesc('i.is_preferred')->orderBy('i.code_number')
                ->get([
                    's.link_id', 'i.uuid', 'i.code', 'i.name', 'i.status', 'i.is_preferred', 's.direction', 'i.unit_code',
                    DB::raw('(SELECT COALESCE(sum(sl.quantity), 0) FROM inv_stock_levels sl WHERE sl.item_id = i.id) AS stock'),
                ])
                ->map(function ($s) use ($user) {
                    $s->stock = $user->can('inventory.stock.view') ? $this->number($s->stock) : null;

                    return $s;
                }),
            'can' => [
                'edit' => $user->can('inventory.item.edit'),
                'delete' => $user->can('inventory.item.delete'),
                'preferred' => $user->can('inventory.substitute.manage'),
                'substitutes' => $user->can('inventory.substitute.manage'),
                'label' => $user->can('inventory.label.print'),
            ],
        ];

        if ($user->can('inventory.stock.view')) {
            $result['stock'] = [
                'unit' => $item->unit_code,
                'min_stock' => $this->number($item->min_stock),
                'total' => $this->number((string) DB::table('inv_stock_levels')->where('item_id', $item->id)->sum('quantity')),
                'levels' => DB::table('inv_stock_levels as sl')
                    ->join('inv_warehouses as w', 'w.id', '=', 'sl.warehouse_id')
                    ->leftJoin('inv_storage_locations as l', 'l.id', '=', 'sl.location_id')
                    ->where('sl.item_id', $item->id)->where('sl.quantity', '<>', 0)
                    ->orderBy('w.sort')->orderBy('w.name')
                    ->get(['w.name as warehouse', 'l.code as location', 'sl.quantity'])
                    ->map(fn ($r) => ['warehouse' => $r->warehouse, 'location' => $r->location, 'quantity' => $this->number($r->quantity)]),
            ];
            // reserved by work orders (parts ordered, not taken from stock yet)
            if (DB::selectOne("SELECT to_regclass('prd_reservations') IS NOT NULL AS ok")->ok) {
                $res = DB::table('prd_reservations as r')->join('prd_work_orders as w', 'w.id', '=', 'r.wo_id')->join('inv_items as p', 'p.id', '=', 'w.item_id')
                    ->where('r.item_id', $item->id)->groupBy('w.id', 'w.uuid', 'w.number', 'w.status', 'p.name', 'p.part_number')->orderBy('w.id')
                    ->get(['w.uuid', 'w.number', 'w.status', 'p.name', 'p.part_number', DB::raw('sum(r.quantity) AS quantity')]);
                $reserved = (float) $res->sum('quantity');
                $result['stock']['reserved'] = $this->number((string) $reserved);
                $result['stock']['free'] = $this->number((string) ((float) $result['stock']['total'] - $reserved));
                $result['stock']['reservations'] = $res->map(fn ($r) => ['number' => $r->number, 'product' => $r->part_number ?: $r->name, 'quantity' => $this->number((string) $r->quantity),
                    'url' => \Illuminate\Support\Facades\Route::has('production.wos.show') ? route('production.wos.show', $r->uuid) : null])->values();
            }
        }

        if ($user->can('inventory.price.view')) {
            $result['cost'] = [
                'price' => $this->number($item->cost_price),
                'currency' => $item->cost_currency,
                'updated_at' => $item->cost_updated_at,
                'status' => $item->cost_status ?? null,   // 'unverified' = not approved yet (grey), 'costing' = production cost from the BOM costing
                'note' => $item->cost_status === 'costing' ? $item->cost_note : null,
            ];
        }
        $result['lastCount'] = DB::table('inv_stock_counts as sc')->leftJoin('users as u', 'u.id', '=', 'sc.user_id')
            ->where('sc.item_id', $item->id)->orderByDesc('sc.counted_at')->first(['sc.counted_at', 'u.name as user']);
        $result['can']['count'] = $user->can('inventory.stock.count');
        $result['can']['history'] = $user->can('inventory.stock.view');
        if ($user->can('inventory.stock.count')) {
            $result['warehouses'] = DB::table('inv_warehouses')->where('is_active', true)->orderBy('sort')->get(['id', 'name', 'is_default']);
        }

        if ($user->can('inventory.supplier.view')) {
            $result['suppliers'] = ItemSupplierController::listFor((int) $item->id, $user->can('inventory.price.view'));
        }

        return response()->json($result);
    }

    // ------------------------------------------------------------------ create / edit

    public function create(Request $request): Response
    {
        $categoryId = (int) $request->query('category', '0') ?: null;

        return Inertia::render('inventory/items/Edit', $this->formProps(null, $categoryId));
    }

    public function edit(string $uuid): Response
    {
        $item = $this->findItem($uuid);

        return Inertia::render('inventory/items/Edit', $this->formProps($item, (int) $item->category_id));
    }

    /** Attributes and hidden fields of a category (the form reloads them when the category changes). */
    public function schema(int $category): JsonResponse
    {
        $schema = $this->schemas->for($category);

        return response()->json([
            'attributes' => $schema['attributes'],
            'hidden' => $schema['hidden'],
            'name_template' => $schema['name_template'],
            'smd_packing_type_id' => $schema['smd_packing_type_id'],
        ]);
    }

    /** Name the item would get from the category template. */
    public function namePreview(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('inventory.item.create') || $request->user()->can('inventory.item.edit'), 403);
        $categoryId = (int) $request->input('category_id');
        if ($categoryId <= 0) {
            return response()->json(['name' => null]);
        }

        $schema = $this->schemas->for($categoryId);
        try {
            $rows = $this->values->parse(array_map(fn ($a) => ['is_required' => false] + $a, $schema['attributes']), (array) $request->input('attributes', []));
        } catch (ValidationException) {
            return response()->json(['name' => null]); // incomplete input while typing
        }

        return response()->json([
            'name' => $this->values->buildName($schema['name_template'], $schema['attributes'], $rows, $request->only([
                'part_number', 'manufacturer_id', 'package_id', 'mounting_type_id', 'packing_type_id',
            ])),
            'template' => $schema['name_template'],
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        [$data, $schema, $rows] = $this->validated($request, null);

        $extra = $request->validate([
            'initial_quantity' => ['nullable', 'numeric', 'gt:0', 'max:999999999'],
            'initial_warehouse_id' => ['nullable', 'required_with:initial_quantity', 'integer', Rule::exists('inv_warehouses', 'id')->where('is_active', true)],
        ]);
        if (! empty($extra['initial_quantity']) && ! $request->user()->can('inventory.stock.move')) {
            throw ValidationException::withMessages(['initial_quantity' => 'You are not allowed to enter stock.']);
        }

        $uuid = $this->guardWrite(function () use ($request, $data, $schema, $rows, $extra): string {
            $userId = (int) $request->user()->id;
            $data['created_by'] = $data['updated_by'] = $userId;
            if ($request->hasFile('image')) {
                $data['image_file_id'] = $this->images->store($request->file('image'), $userId);
            }

            $id = DB::table('inv_items')->insertGetId($data);
            $this->values->save($id, $schema['attributes'], $rows);
            $this->linkSamePart($request, $id, $data['part_number'] ?? null, $userId);

            if (! empty($extra['initial_quantity'])) {
                DB::table('inv_stock_movements')->insert([
                    'item_id' => $id,
                    'warehouse_id' => $extra['initial_warehouse_id'],
                    'quantity' => $extra['initial_quantity'],
                    'movement_type' => 'initial',
                    'note' => 'Initial quantity entered with the new item',
                    'user_id' => $userId,
                ]);
            }

            return (string) DB::table('inv_items')->where('id', $id)->value('uuid');
        });

        $code = DB::table('inv_items')->where('uuid', $uuid)->value('code');

        return redirect('/inventory?item=' . $uuid)->with('success', "Item {$code} created.");
    }

    public function update(Request $request, string $uuid): RedirectResponse
    {
        $item = $this->findItem($uuid);
        [$data, $schema, $rows] = $this->validated($request, $item);
        $version = (int) $request->validate(['version' => ['required', 'integer']])['version'];

        $this->guardWrite(function () use ($request, $item, $data, $schema, $rows, $version): void {
            $userId = (int) $request->user()->id;
            $data['updated_by'] = $userId;
            if ($request->hasFile('image')) {
                $data['image_file_id'] = $this->images->store($request->file('image'), $userId);
            } elseif ($request->boolean('remove_image')) {
                $data['image_file_id'] = null;
            }

            $this->updateVersioned('inv_items', (int) $item->id, $version, $data);
            $this->values->save((int) $item->id, $schema['attributes'], $rows);
            $this->linkSamePart($request, (int) $item->id, $data['part_number'] ?? null, $userId);
        });

        return redirect('/inventory?item=' . $uuid)->with('success', "Item {$item->code} saved.");
    }

    /**
     * One cell of the "Edit" view of the list: a technical parameter (a_<id>) or a simple item field.
     * Returns the value as shown in the list and the (possibly rebuilt) name.
     */
    public function updateCell(Request $request, string $uuid): JsonResponse
    {
        abort_unless($this->layouts->enabled(), 404);
        $item = $this->findItem($uuid);
        $data = $request->validate(['key' => ['required', 'string', 'max:30'], 'value' => ['nullable']]);
        $key = (string) $data['key'];
        $value = $data['value'] ?? null;
        if (is_array($value) || is_object($value)) {
            throw ValidationException::withMessages(['value' => 'Wrong value.']);
        }
        $value = $value === null ? '' : trim((string) $value);
        $schema = $this->schemas->for((int) $item->category_id);
        $userId = (int) $request->user()->id;

        if (preg_match('/^a_(\d+)$/', $key, $m)) {
            $attr = collect($schema['attributes'])->first(fn ($a) => (int) $a['id'] === (int) $m[1]);
            if ($attr === null) {
                throw ValidationException::withMessages(['value' => 'This parameter is not used in the category of this item.']);
            }
            try {
                $rows = $this->values->parse([$attr], [(int) $attr['id'] => $value]);
            } catch (ValidationException $e) {
                throw ValidationException::withMessages(['value' => (string) collect($e->errors())->flatten()->first()]);
            }
            $this->guardWrite(function () use ($item, $attr, $rows, $schema, $userId): void {
                $this->values->save((int) $item->id, [$attr], $rows);
                DB::table('inv_items')->where('id', $item->id)->update(['updated_by' => $userId, 'updated_at' => now()]);
                $this->refreshAutoName((int) $item->id, $schema);
            });
            $stored = $this->values->load((int) $item->id)[(int) $attr['id']] ?? null;
            $display = $this->values->display($attr, $stored);
            $edit = $stored === null ? '' : ($attr['data_type'] === 'quantity' ? (string) ($stored->value_text ?? '') : $this->values->formValue($attr, $stored));
        } else {
            $field = ListLayouts::FIELDS[$key][1] ?? null;
            if ($field === null) {
                throw ValidationException::withMessages(['value' => 'This column cannot be edited here.']);
            }
            if (in_array($field, $schema['hidden'], true)) {
                throw ValidationException::withMessages(['value' => 'This field is hidden in the category of this item.']);
            }
            if ($field === 'country_of_origin') {
                $value = strtoupper($value);
            }
            $rules = match ($field) {
                'part_number' => ['nullable', 'string', 'max:100', function (string $a, mixed $v, \Closure $fail) use ($item): void {
                    $other = DB::table('inv_items')->whereNull('deleted_at')->whereRaw('lower(trim(part_number)) = lower(?)', [trim((string) $v)])
                        ->where('id', '<>', $item->id)->first(['code', 'name']);
                    if ($other) {
                        // a same part number needs the question "substitute?" – only in Edit item
                        $fail("{$other->code} {$other->name} has this part number too – change it in Edit item (it asks whether they are substitutes).");
                    }
                }],
                'manufacturer_id' => ['nullable', 'integer', Rule::exists('inv_manufacturers', 'id')],
                'package_id' => ['nullable', 'integer', Rule::exists('inv_packages', 'id')],
                'mounting_type_id' => ['nullable', 'integer', Rule::exists('inv_mounting_types', 'id')],
                'packing_type_id' => ['nullable', 'integer', Rule::exists('inv_packing_types', 'id')],
                'pack_quantity' => ['nullable', 'numeric', 'gt:0', 'max:999999999'],
                'min_stock' => ['nullable', 'numeric', 'min:0', 'max:999999999'],
                'rohs', 'lifecycle', 'msl' => ['nullable', Rule::in(array_keys(ItemFields::CHOICES[$field]))],
                'hs_code' => ['nullable', 'regex:/^[0-9.]{4,14}$/'],
                'country_of_origin' => ['nullable', 'regex:/^[A-Z]{2}$/'],
                'datasheet_url' => ['nullable', 'url:http,https', 'max:1000'],
                'description' => ['nullable', 'string', 'max:5000'],
                default => ['prohibited'],
            };
            $validator = \Illuminate\Support\Facades\Validator::make(['value' => $value === '' ? null : $value], ['value' => $rules], [
                'value.regex' => $field === 'hs_code' ? 'HS code: digits and dots only (e.g. 8533.21).' : 'Use the 2-letter country code, e.g. IN, CN, DE.',
            ]);
            $validator->validate();
            $new = $value === '' ? null : $value;
            if ($new === null && in_array($field, ['rohs', 'lifecycle'], true)) {
                $new = 'unknown';
            }
            if ($new === null && $field === 'min_stock') {
                $new = 0;
            }
            $this->guardWrite(function () use ($item, $field, $new, $schema, $userId): void {
                DB::table('inv_items')->where('id', $item->id)->update([$field => $new, 'updated_by' => $userId, 'updated_at' => now()]);
                $this->refreshAutoName((int) $item->id, $schema);
            });
            $display = match (true) {
                $new === null => null,
                isset(ItemFields::CHOICES[$field]) => ItemFields::CHOICES[$field][$new] ?? (string) $new,
                $field === 'manufacturer_id' => DB::table('inv_manufacturers')->where('id', $new)->value('name'),
                $field === 'package_id' => DB::table('inv_packages')->where('id', $new)->value('name'),
                $field === 'mounting_type_id' => DB::table('inv_mounting_types')->where('id', $new)->value('name'),
                $field === 'packing_type_id' => DB::table('inv_packing_types')->where('id', $new)->value('name'),
                default => (string) $new,
            };
        }

        return response()->json([
            'value' => $display,                     // as shown in the list
            'raw' => isset($new) ? $new : null,      // stored value of an item field (id of a dictionary, code of a choice)
            'edit' => isset($edit) ? (is_bool($edit) ? ($edit ? '1' : '0') : (string) $edit) : null,   // parameter as it goes into the cell editor
            'name' => DB::table('inv_items')->where('id', $item->id)->value('name'),
        ]);
    }

    /** "Delete" archives the item; its history (stock, prices, audit) stays. */
    public function destroy(string $uuid): RedirectResponse
    {
        $item = $this->findItem($uuid);
        $this->guardWrite(fn () => DB::table('inv_items')->where('id', $item->id)->update(['deleted_at' => now()]));

        return redirect('/inventory')->with('success', "Item {$item->code} deleted (archived).");
    }

    public function togglePreferred(string $uuid): JsonResponse
    {
        $item = $this->findItem($uuid);
        $this->guardWrite(fn () => DB::table('inv_items')->where('id', $item->id)->update(['is_preferred' => ! $item->is_preferred]));

        return response()->json(['is_preferred' => ! $item->is_preferred]);
    }

    // ------------------------------------------------------------------ helpers

    private function findItem(string $uuid): object
    {
        abort_unless((bool) preg_match('/^[0-9a-f-]{36}$/', $uuid), 404);
        $item = DB::table('inv_items')->where('uuid', $uuid)->whereNull('deleted_at')->first();
        abort_if($item === null, 404);

        return $item;
    }

    /**
     * @return array{0: array<string, mixed>, 1: array<string, mixed>, 2: array<int, array<string, mixed>>}
     */
    private function validated(Request $request, ?object $item): array
    {
        if (is_string($request->input('country_of_origin'))) {
            $request->merge(['country_of_origin' => strtoupper(trim($request->input('country_of_origin')))]);
        }

        $data = $request->validate([
            'category_id' => ['required', 'integer', Rule::exists('inv_categories', 'id')->whereNull('deleted_at')],
            'name' => ['nullable', 'string', 'max:255'],
            'name_is_auto' => ['required', 'boolean'],
            'description' => ['nullable', 'string', 'max:5000'],
            'manufacturer_id' => ['nullable', 'integer', Rule::exists('inv_manufacturers', 'id')],
            // not unique: other manufacturers use the same numbers (the form asks whether to link them as substitutes)
            'part_number' => ['nullable', 'string', 'max:100'],
            'rohs' => ['required', Rule::in(array_keys(ItemFields::CHOICES['rohs']))],
            'package_id' => ['nullable', 'integer', Rule::exists('inv_packages', 'id')],
            'mounting_type_id' => ['nullable', 'integer', Rule::exists('inv_mounting_types', 'id')],
            'packing_type_id' => ['nullable', 'integer', Rule::exists('inv_packing_types', 'id')],
            'pack_quantity' => ['nullable', 'numeric', 'gt:0', 'max:999999999'],
            'production_moq' => ['nullable', 'numeric', 'gt:0', 'max:999999999'],
            'unit_code' => ['required', Rule::exists('inv_units', 'code')],
            'status' => ['required', Rule::in(array_keys(ItemFields::CHOICES['status']))],
            'lifecycle' => ['required', Rule::in(array_keys(ItemFields::CHOICES['lifecycle']))],
            'msl' => ['nullable', Rule::in(array_keys(ItemFields::CHOICES['msl']))],
            'is_esd_sensitive' => ['required', 'boolean'],
            'min_stock' => ['required', 'numeric', 'min:0', 'max:999999999'],
            'reorder_qty' => ['nullable', 'numeric', 'gt:0', 'max:999999999'],
            'lead_time_days' => ['nullable', 'integer', 'min:0', 'max:3650'],
            'hs_code' => ['nullable', 'regex:/^[0-9.]{4,14}$/'],
            'country_of_origin' => ['nullable', 'regex:/^[A-Z]{2}$/'],
            'weight_g' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            'barcode' => ['nullable', 'string', 'max:100', Rule::unique('inv_items', 'barcode')->ignore($item?->id)],
            'datasheet_url' => ['nullable', 'url:http,https', 'max:1000'],
            'is_assembly' => ['required', 'boolean'],
            'is_preferred' => ['required', 'boolean'],
            'in_catalog' => ['nullable', 'boolean'],
            'comment' => ['nullable', 'string', 'max:5000'],
            'cost_price' => ['nullable', 'numeric', 'min:0', 'max:999999999'],
            'image' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:10240'],
            'attributes' => ['nullable', 'array'],
        ], [
            'hs_code.regex' => 'HS code: digits and dots only (e.g. 8533.21).',
            'country_of_origin.regex' => 'Use the 2-letter country code, e.g. IN, CN, DE.',
        ]);

        $schema = $this->schemas->for((int) $data['category_id']);
        $rows = $this->values->parse($schema['attributes'], (array) ($data['attributes'] ?? []));

        // fields hidden in this section/category keep their stored values
        foreach ($schema['hidden'] as $field) {
            unset($data[$field]);
        }

        $auto = (bool) $data['name_is_auto'] && $schema['name_template'] !== null;
        $built = $auto ? $this->values->buildName($schema['name_template'], $schema['attributes'], $rows, $data) : null;
        $data['name'] = $built ?? trim((string) ($data['name'] ?? ''));
        if ($data['name'] === '') {
            throw ValidationException::withMessages(['name' => $auto
                ? 'The name template gave an empty name. Fill in the attributes or enter the name manually.'
                : 'Enter a name.']);
        }
        $data['name_is_auto'] = $auto;

        // cost price: only with the permission; the date changes when the price changes
        if ($request->user()->can('inventory.price.edit')) {
            $newCost = ($data['cost_price'] ?? '') === '' ? null : (float) $data['cost_price'];
            $oldCost = $item?->cost_price !== null ? (float) $item->cost_price : null;
            $data['cost_price'] = $newCost;
            if ($newCost !== $oldCost) {
                $data['cost_currency'] = $newCost !== null ? ($item?->cost_currency ?: 'INR') : null;   // keeps USD / EUR (set in Finance)
                $data['cost_updated_at'] = $newCost !== null ? now() : null;
            }
        } else {
            unset($data['cost_price']);
        }

        foreach (['description', 'part_number', 'hs_code', 'country_of_origin', 'barcode', 'datasheet_url', 'comment'] as $key) {
            if (array_key_exists($key, $data)) {
                $data[$key] = ($data[$key] ?? '') === '' ? null : trim((string) $data[$key]);
            }
        }
        unset($data['attributes'], $data['image']);

        // Products Catalog: only with the permission and only in categories that allow it (otherwise the flag stays as it is)
        if (! array_key_exists('in_catalog', $data) || $data['in_catalog'] === null || ! $request->user()->can('sales.catalog.manage') || ! self::hasCatalog()
            || ! DB::table('sal_catalog_categories')->where('category_id', $data['category_id'])->exists()) {
            unset($data['in_catalog']);
        } else {
            $data['in_catalog'] = (bool) $data['in_catalog'];
        }

        return [$data, $schema, $rows];
    }

    /** @return array<string, mixed> */
    /**
     * Items with the same part number (for the question in the form: link them as substitutes?).
     * GET ?part_number=…&except=uuid
     */
    public function samePart(Request $request): \Illuminate\Http\JsonResponse
    {
        $d = $request->validate(['part_number' => ['required', 'string', 'max:100'], 'except' => ['nullable', 'uuid']]);
        $except = isset($d['except']) ? DB::table('inv_items')->where('uuid', $d['except'])->value('id') : null;
        $rows = DB::table('inv_items as i')->leftJoin('inv_manufacturers as m', 'm.id', '=', 'i.manufacturer_id')
            ->leftJoin('inv_categories as c', 'c.id', '=', 'i.category_id')->leftJoin('inv_sections as s', 's.id', '=', 'c.section_id')
            ->whereNull('i.deleted_at')->whereRaw('lower(trim(i.part_number)) = lower(trim(?))', [$d['part_number']])
            ->when($except, fn ($q) => $q->where('i.id', '<>', $except))->orderBy('i.code_number')->limit(20)
            ->get(['i.id', 'i.uuid', 'i.code', 'i.name', 'i.part_number', 'i.status', 'm.name as manufacturer', 'c.name as category', 's.name as section']);
        $linked = $except ? DB::table('inv_item_substitutes')->where('item_id', $except)->pluck('substitute_id')
            ->merge(DB::table('inv_item_substitutes')->where('substitute_id', $except)->pluck('item_id'))->map(fn ($v) => (int) $v)->all() : [];

        return response()->json(['items' => $rows->map(fn ($r) => ['uuid' => $r->uuid, 'code' => $r->code, 'name' => $r->name, 'part_number' => $r->part_number,
            'status' => $r->status, 'manufacturer' => $r->manufacturer, 'category' => trim(($r->section ? $r->section . ' › ' : '') . $r->category),
            'linked' => in_array((int) $r->id, $linked, true)])->values()]);
    }

    /** Items with the same part number that the user ticked in the form become substitutes (both ways). */
    private function linkSamePart(Request $request, int $itemId, ?string $partNumber, int $userId): void
    {
        $uuids = array_filter((array) $request->input('substitute_of', []), 'is_string');
        if ($uuids === [] || trim((string) $partNumber) === '') {
            return;
        }
        $ids = DB::table('inv_items')->whereIn('uuid', array_slice($uuids, 0, 20))->whereNull('deleted_at')
            ->whereRaw('lower(trim(part_number)) = lower(trim(?))', [$partNumber])->pluck('id');
        foreach ($ids as $id) {
            \Modules\Inventory\Support\PartMatch::linkSubstitutes($itemId, (int) $id, 'Same part number', $userId);
        }
    }

    /** The Sales module (Products Catalog) is installed. */
    private static function hasCatalog(): bool
    {
        static $has = null;

        return $has ??= (bool) DB::selectOne("SELECT to_regclass('sal_catalog_categories') IS NOT NULL AS ok")->ok;
    }

    private function formProps(?object $item, ?int $categoryId): array
    {
        $schema = $categoryId ? $this->schemas->for($categoryId) : null;
        $stored = $item ? $this->values->load((int) $item->id) : [];

        $attributeValues = [];
        foreach ($schema['attributes'] ?? [] as $attr) {
            $attributeValues[(string) $attr['id']] = $this->values->formValue($attr, $stored[(int) $attr['id']] ?? null);
        }

        $image = $item?->image_file_id ? DB::table('files')->where('id', $item->image_file_id)->value('uuid') : null;
        $defaultImage = $item?->package_id ? DB::selectOne('SELECT inv_default_image_uuid(?, ?) AS u', [$item->package_id, $item->category_id])->u : null;
        $defaultWarehouse = DB::table('inv_warehouses')->where('is_default', true)->value('id');

        $categories = DB::table('inv_categories')->whereNull('deleted_at')->where('is_active', true)
            ->orderBy('section_id')->orderBy('path')->get(['id', 'section_id', 'parent_id', 'name', 'sort', 'depth']);

        return [
            'item' => $item ? [
                'cost_price' => request()->user()->can('inventory.price.view') ? $this->number($item->cost_price) : null,
                'cost_currency' => $item->cost_currency ?? null,
                'uuid' => $item->uuid,
                'code' => $item->code,
                'version' => $item->version,
                'image' => $image ? route('inventory.files.show', [$image, 'large']) : null,
                'default_image' => $defaultImage ? route('inventory.files.show', [$defaultImage, 'large']) : null,
                'package' => $item->package_id ? DB::table('inv_packages')->where('id', $item->package_id)->value('name') : null,
                'category_chain' => array_map(fn ($c) => ['id' => $c->id, 'name' => $c->name], $schema['ancestors'] ?? []),
                'values' => collect((array) $item)->only(array_merge(array_keys(ItemFields::FIELDS), ['category_id', 'name_is_auto']))
                    ->map(fn ($v, $k) => in_array($k, ['min_stock', 'reorder_qty', 'weight_g', 'pack_quantity', 'production_moq'], true) ? $this->number($v) : $v),
            ] : null,
            'categoryId' => $categoryId,
            // Products Catalog (Sales): categories where the "Add to Products Catalog" box is shown
            'catalog' => request()->user()->can('sales.catalog.manage') && self::hasCatalog()
                ? ['categories' => DB::table('sal_catalog_categories')->pluck('category_id')->map(fn ($v) => (int) $v)->all(), 'in' => (bool) ($item->in_catalog ?? false)]
                : null,
            'schema' => $schema ? [
                'attributes' => $schema['attributes'],
                'hidden' => $schema['hidden'],
                'name_template' => $schema['name_template'],
                'smd_packing_type_id' => $schema['smd_packing_type_id'],
            ] : null,
            'attributeValues' => (object) $attributeValues,
            'sections' => DB::table('inv_sections')->whereNull('deleted_at')->orderBy('sort')->orderBy('name')->get(['id', 'name']),
            'categories' => $this->orderTree($categories->all()),
            'manufacturers' => DB::table('inv_manufacturers')->where('is_active', true)->orderBy('name')->get(['id', 'name']),
            'packages' => DB::table('inv_packages')->where('is_active', true)->orderBy('sort')->orderBy('name')->get(['id', 'name']),
            'mountingTypes' => DB::table('inv_mounting_types')->where('is_active', true)->orderBy('sort')->get(['id', 'name']),
            'packingTypes' => DB::table('inv_packing_types')->where('is_active', true)->orderBy('sort')->get(['id', 'name']),
            'units' => DB::table('inv_units')->where('is_active', true)->orderBy('sort')->get(['code', 'name']),
            'warehouses' => DB::table('inv_warehouses')->where('is_active', true)->orderBy('sort')->get(['id', 'name']),
            'defaultWarehouseId' => $defaultWarehouse,
            'choices' => ItemFields::CHOICES,
            'fieldLabels' => collect(ItemFields::FIELDS)->map(fn ($f) => $f[0]),
            // suppliers with catalogue numbers (existing items; edited at once, not with "Save")
            'supplierLinks' => $item && request()->user()->can('inventory.supplier.view')
                ? ItemSupplierController::listFor((int) $item->id, request()->user()->can('inventory.price.view')) : null,
            'supplierOptions' => $item && request()->user()->can('inventory.supplier.manage')
                ? DB::table('inv_suppliers')->whereNull('deleted_at')->where('is_active', true)->orderBy('name')->get(['id', 'name']) : [],
        ];
    }

    /**
     * Parents before children, siblings by sort/name; adds "level".
     *
     * @param list<object> $rows
     * @return list<object>
     */
    private function orderTree(array $rows): array
    {
        usort($rows, fn ($a, $b) => [$a->sort, $a->name] <=> [$b->sort, $b->name]);
        $children = [];
        foreach ($rows as $row) {
            $children[$row->parent_id ?? 0][] = $row;
        }
        $result = [];
        $walk = function (int $parent, int $level) use (&$walk, &$result, $children): void {
            foreach ($children[$parent] ?? [] as $row) {
                $row->level = $level;
                $result[] = $row;
                $walk((int) $row->id, $level + 1);
            }
        };
        $walk(0, 0);

        return $result;
    }

    /**
     * Name built again from the template after a cell edit (only items with an automatic name).
     *
     * @param array<string, mixed> $schema
     */
    private function refreshAutoName(int $itemId, array $schema): void
    {
        $this->values->refreshName($itemId, $schema);
    }

    private function number(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        $s = (string) $value;

        return str_contains($s, '.') ? rtrim(rtrim($s, '0'), '.') : $s;
    }
}
