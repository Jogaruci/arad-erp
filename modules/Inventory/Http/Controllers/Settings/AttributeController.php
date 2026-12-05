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

/** Definitions of technical attributes (Resistance, Capacitance, ...) and their option lists. */
final class AttributeController extends Controller
{
    use HandlesDatabaseWrites;

    public const DATA_TYPES = [
        'text' => 'Text',
        'quantity' => 'Value with unit (10k, 100nF, 125mW)',
        'decimal' => 'Decimal number',
        'integer' => 'Whole number',
        'option' => 'Choice from a list',
        'tristate' => 'Yes / No / No info',
        'boolean' => 'Yes / No',
        'date' => 'Date',
        'url' => 'Link (URL)',
    ];

    public function index(): Response
    {
        $attributes = DB::table('inv_attribute_definitions as d')
            ->orderBy('d.name')
            ->get([
                'd.id', 'd.code', 'd.name', 'd.data_type', 'd.unit', 'd.show_unit_in_name',
                'd.description', 'd.is_active', 'd.version',
                DB::raw('(SELECT count(*) FROM inv_attribute_assignments a WHERE a.attribute_id = d.id) AS assignments_count'),
                DB::raw('(SELECT count(*) FROM inv_item_attribute_values v WHERE v.attribute_id = d.id) AS values_count'),
                DB::raw("(SELECT COALESCE(json_agg(o.value ORDER BY o.sort, o.value), '[]'::json) FROM inv_attribute_options o WHERE o.attribute_id = d.id AND o.is_active) AS options"),
            ])
            ->map(function ($row) {
                $row->options = json_decode((string) $row->options, true) ?: [];

                return $row;
            });

        return Inertia::render('inventory/settings/Attributes', [
            'attributes' => $attributes,
            'dataTypes' => self::DATA_TYPES,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validated($request, null);
        $options = $data['options'];
        unset($data['options']);

        $this->guardWrite(function () use ($data, $options): void {
            $id = DB::table('inv_attribute_definitions')->insertGetId($data);
            $this->syncOptions($id, $data['data_type'], $options);
        });

        return back()->with('success', "Attribute {$data['name']} created.");
    }

    public function update(Request $request, int $attribute): RedirectResponse
    {
        $current = DB::table('inv_attribute_definitions')->where('id', $attribute)->first();
        abort_if($current === null, 404);

        $data = $this->validated($request, $current);
        $version = (int) $request->validate(['version' => ['required', 'integer']])['version'];
        $options = $data['options'];
        unset($data['options'], $data['code']); // the code is used in name templates: fixed after creation

        if ($data['data_type'] !== $current->data_type
            && DB::table('inv_item_attribute_values')->where('attribute_id', $attribute)->exists()) {
            throw ValidationException::withMessages(['data_type' => 'The type cannot be changed: items already have values for this attribute.']);
        }

        $this->guardWrite(function () use ($attribute, $version, $data, $options): void {
            $this->updateVersioned('inv_attribute_definitions', $attribute, $version, $data);
            $this->syncOptions($attribute, $data['data_type'], $options);
        });

        return back()->with('success', 'Attribute saved.');
    }

    public function destroy(int $attribute): RedirectResponse
    {
        if (DB::table('inv_item_attribute_values')->where('attribute_id', $attribute)->exists()) {
            throw ValidationException::withMessages(['general' => 'Items already have values for this attribute. Deactivate it instead.']);
        }

        $this->guardWrite(function () use ($attribute): void {
            DB::table('inv_attribute_assignments')->where('attribute_id', $attribute)->delete();
            DB::table('inv_attribute_definitions')->where('id', $attribute)->delete();
        });

        return back()->with('success', 'Attribute deleted.');
    }

    // ------------------------------------------------------------------

    /** @return array<string, mixed> */
    private function validated(Request $request, ?object $current): array
    {
        $data = $request->validate([
            'code' => $current ? ['nullable'] : ['required', 'string', 'max:40', 'regex:/^[a-z][a-z0-9_]*$/', Rule::unique('inv_attribute_definitions', 'code')],
            'name' => ['required', 'string', 'max:100'],
            'data_type' => ['required', Rule::in(array_keys(self::DATA_TYPES))],
            'unit' => ['nullable', 'string', 'max:20', 'required_if:data_type,quantity'],
            'show_unit_in_name' => ['required', 'boolean'],
            'description' => ['nullable', 'string', 'max:1000'],
            'is_active' => ['required', 'boolean'],
            'options' => ['array', 'max:500'],
            'options.*' => ['string', 'max:100'],
        ], [
            'code.regex' => 'Use lower-case letters, digits and underscores, starting with a letter (e.g. forward_voltage).',
            'unit.required_if' => 'A value with unit needs a unit symbol, e.g. Ω, F, W, V, A.',
        ]);

        $data['description'] = $data['description'] ?? '';
        $data['unit'] = ($data['unit'] ?? '') === '' ? null : trim($data['unit']);
        $data['options'] = array_values(array_unique(array_filter(array_map('trim', $data['options'] ?? []), 'strlen')));

        if ($data['data_type'] === 'option' && $data['options'] === []) {
            throw ValidationException::withMessages(['options' => 'Enter at least one option (one per line).']);
        }

        return $data;
    }

    /**
     * Options in the list become active (in this order); options no longer listed
     * are deactivated, not deleted, because items may still use them.
     *
     * @param list<string> $options
     */
    private function syncOptions(int $attributeId, string $dataType, array $options): void
    {
        if ($dataType !== 'option') {
            return;
        }

        $existing = DB::table('inv_attribute_options')->where('attribute_id', $attributeId)->get(['id', 'value']);
        $byValue = [];
        foreach ($existing as $row) {
            $byValue[mb_strtolower($row->value)] = $row->id;
        }

        $activeIds = [];
        foreach ($options as $i => $value) {
            $sort = ($i + 1) * 10;
            $key = mb_strtolower($value);
            if (isset($byValue[$key])) {
                DB::table('inv_attribute_options')->where('id', $byValue[$key])
                    ->update(['value' => $value, 'sort' => $sort, 'is_active' => true]);
                $activeIds[] = $byValue[$key];
            } else {
                $activeIds[] = DB::table('inv_attribute_options')->insertGetId([
                    'attribute_id' => $attributeId, 'value' => $value, 'sort' => $sort, 'is_active' => true,
                ]);
            }
        }

        DB::table('inv_attribute_options')->where('attribute_id', $attributeId)
            ->whereNotIn('id', $activeIds ?: [0])->update(['is_active' => false]);
    }
}
