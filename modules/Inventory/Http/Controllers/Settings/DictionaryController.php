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

/**
 * Simple lists edited in Inventory > Settings: manufacturers, packages,
 * mounting types, packing types and warehouses. One controller, configured
 * per list; the Vue page builds its table from the same field definitions.
 */
final class DictionaryController extends Controller
{
    use HandlesDatabaseWrites;

    /**
     * field types: text, url, textarea, integer, boolean, code (upper-case code)
     *
     * @return array<string, array{table: string, title: string, singular: string, description: string, order: list<string>, fields: array<string, array<string, mixed>>}>
     */
    public static function lists(): array
    {
        $nameSortActive = [
            'name' => ['label' => 'Name', 'type' => 'text', 'rules' => ['required', 'string', 'max:100'], 'unique_ci' => true],
            'sort' => ['label' => 'Order', 'type' => 'integer', 'rules' => ['required', 'integer', 'min:0', 'max:100000'], 'default' => 0],
            'is_active' => ['label' => 'Active', 'type' => 'boolean', 'rules' => ['required', 'boolean'], 'default' => true],
        ];

        return [
            'manufacturers' => [
                'table' => 'inv_manufacturers',
                'title' => 'Manufacturers',
                'singular' => 'manufacturer',
                'description' => 'Component manufacturers (Yageo, Texas Instruments, ...).',
                'order' => ['name'],
                'fields' => [
                    'name' => $nameSortActive['name'],
                    'website' => ['label' => 'Website', 'type' => 'url', 'rules' => ['nullable', 'url:http,https', 'max:255']],
                    'is_active' => $nameSortActive['is_active'],
                ],
            ],
            'packages' => [
                'table' => 'inv_packages',
                'title' => 'Packages',
                'singular' => 'package',
                'description' => 'Case / package sizes: 0402, SOT-23, SOIC-8, ...',
                'order' => ['sort', 'name'],
                'fields' => $nameSortActive,
            ],
            'mounting-types' => [
                'table' => 'inv_mounting_types',
                'title' => 'Mounting',
                'singular' => 'mounting type',
                'description' => 'TH, SMD, Cable, Other ...',
                'order' => ['sort', 'name'],
                'fields' => $nameSortActive,
            ],
            'packing-types' => [
                'table' => 'inv_packing_types',
                'title' => 'Packing',
                'singular' => 'packing type',
                'description' => 'Reel, Cut Tape, Tube, Tray, Bag ...',
                'order' => ['sort', 'name'],
                'fields' => $nameSortActive,
            ],
            'warehouses' => [
                'table' => 'inv_warehouses',
                'title' => 'Warehouses',
                'singular' => 'warehouse',
                'description' => 'Warehouses holding stock. Exactly one can be the default.',
                'order' => ['sort', 'name'],
                'fields' => [
                    'code' => ['label' => 'Code', 'type' => 'code', 'rules' => ['required', 'string', 'max:20', 'regex:/^[A-Z0-9][A-Z0-9_-]*$/'], 'unique' => true],
                    'name' => ['label' => 'Name', 'type' => 'text', 'rules' => ['required', 'string', 'max:100']],
                    'address' => ['label' => 'Address', 'type' => 'textarea', 'rules' => ['nullable', 'string', 'max:500']],
                    'is_default' => ['label' => 'Default', 'type' => 'boolean', 'rules' => ['required', 'boolean'], 'default' => false],
                    'sort' => $nameSortActive['sort'],
                    'is_active' => $nameSortActive['is_active'],
                ],
            ],
        ];
    }

    public function index(string $list): Response
    {
        $config = $this->config($list);
        $columns = array_merge(['id', 'version'], array_keys($config['fields']));

        $query = DB::table($config['table'])->select($columns);
        foreach ($config['order'] as $column) {
            $query->orderBy($column);
        }

        $menu = [];
        foreach (self::lists() as $key => $item) {
            $menu[] = ['key' => $key, 'title' => $item['title']];
        }

        return Inertia::render('inventory/settings/Dictionary', [
            'list' => $list,
            'lists' => $menu,
            'title' => $config['title'],
            'singular' => $config['singular'],
            'description' => $config['description'],
            'fields' => collect($config['fields'])->map(fn (array $f, string $key) => [
                'key' => $key, 'label' => $f['label'], 'type' => $f['type'], 'default' => $f['default'] ?? null,
            ])->values(),
            'rows' => $query->get(),
        ]);
    }

    public function store(Request $request, string $list): RedirectResponse
    {
        $config = $this->config($list);
        $data = $this->validated($request, $config, null);

        $this->guardWrite(function () use ($config, $data): void {
            $this->clearOtherDefaults($config, $data, null);
            DB::table($config['table'])->insert($data);
        });

        return back()->with('success', ucfirst($config['singular']) . ' added.');
    }

    public function update(Request $request, string $list, int $id): RedirectResponse
    {
        $config = $this->config($list);
        $data = $this->validated($request, $config, $id);
        $version = (int) $request->validate(['version' => ['required', 'integer']])['version'];

        $this->guardWrite(function () use ($config, $data, $id, $version): void {
            $this->clearOtherDefaults($config, $data, $id);
            $this->updateVersioned($config['table'], $id, $version, $data);
        });

        return back()->with('success', ucfirst($config['singular']) . ' saved.');
    }

    public function destroy(string $list, int $id): RedirectResponse
    {
        $config = $this->config($list);
        $this->guardWrite(fn () => DB::table($config['table'])->where('id', $id)->delete());

        return back()->with('success', ucfirst($config['singular']) . ' deleted.');
    }

    // ------------------------------------------------------------------

    /** @return array<string, mixed> */
    private function config(string $list): array
    {
        return self::lists()[$list] ?? abort(404);
    }

    /**
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     */
    private function validated(Request $request, array $config, ?int $id): array
    {
        if ($request->has('code') && is_string($request->input('code'))) {
            $request->merge(['code' => strtoupper(trim($request->input('code')))]);
        }

        $rules = [];
        foreach ($config['fields'] as $key => $field) {
            $rules[$key] = $field['rules'];
            if (! empty($field['unique'])) {
                $rules[$key][] = Rule::unique($config['table'], $key)->ignore($id);
            }
            if (! empty($field['unique_ci'])) {
                $table = $config['table'];
                $rules[$key][] = function (string $attr, mixed $value, \Closure $fail) use ($table, $key, $id): void {
                    $exists = DB::table($table)->whereRaw("lower({$key}) = lower(?)", [trim((string) $value)])
                        ->when($id, fn ($q) => $q->where('id', '<>', $id))->exists();
                    if ($exists) {
                        $fail('This name already exists.');
                    }
                };
            }
        }

        $data = $request->validate($rules, [
            'code.regex' => 'Use upper-case letters, digits, "-" and "_" (e.g. MAIN, STORE-2).',
        ]);

        foreach ($data as $key => $value) {
            if (is_string($value)) {
                $data[$key] = trim($value) === '' ? null : trim($value);
            }
        }

        return $data;
    }

    /**
     * Only one default warehouse.
     *
     * @param array<string, mixed> $config
     * @param array<string, mixed> $data
     */
    private function clearOtherDefaults(array $config, array $data, ?int $id): void
    {
        if (isset($config['fields']['is_default']) && ! empty($data['is_default'])) {
            DB::table($config['table'])->where('is_default', true)
                ->when($id, fn ($q) => $q->where('id', '<>', $id))
                ->update(['is_default' => false]);
        }
    }
}
