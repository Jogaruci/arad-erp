<?php

declare(strict_types=1);

namespace Modules\Inventory\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Inventory\Support\ItemNameBuilder;
use Modules\Inventory\Support\SiValue;

/**
 * Reading, parsing, saving and displaying technical attribute values,
 * and building the automatic item name.
 */
final class ItemAttributes
{
    public function __construct(private readonly ItemNameBuilder $names)
    {
    }

    /**
     * Turns raw form input (attribute_id => string|bool|null) into value rows.
     * Throws a validation error per attribute ("attributes.<id>").
     *
     * @param list<array<string, mixed>> $schema   CategorySchema attributes
     * @param array<int|string, mixed>   $input
     * @return array<int, array<string, mixed>>   attribute_id => row (only non-empty values)
     */
    public function parse(array $schema, array $input): array
    {
        $rows = [];
        $errors = [];

        foreach ($schema as $attr) {
            $id = (int) $attr['id'];
            $raw = $input[$id] ?? $input[(string) $id] ?? null;
            $text = is_string($raw) ? trim($raw) : $raw;
            $empty = $text === null || $text === '' || ($attr['data_type'] === 'tristate' && $text === 'unknown');

            if ($empty) {
                if ($attr['is_required']) {
                    $errors["attributes.{$id}"] = "{$attr['name']} is required.";
                }
                continue;
            }

            $row = ['value_text' => null, 'value_num' => null, 'value_bool' => null, 'value_date' => null, 'option_id' => null];

            switch ($attr['data_type']) {
                case 'quantity':
                    $num = SiValue::tryParse((string) $text, $attr['unit']);
                    if ($num === null) {
                        $errors["attributes.{$id}"] = "{$attr['name']}: use a value like 10k, 4k7, 100n, 125m.";
                        continue 2;
                    }
                    $row['value_text'] = (string) $text;
                    $row['value_num'] = $num;
                    break;

                case 'decimal':
                case 'integer':
                    $normalized = str_replace(',', '.', (string) $text);
                    $ok = $attr['data_type'] === 'integer'
                        ? preg_match('/^-?\d+$/', $normalized)
                        : is_numeric($normalized);
                    if (! $ok) {
                        $errors["attributes.{$id}"] = "{$attr['name']}: enter a number.";
                        continue 2;
                    }
                    $row['value_text'] = $normalized;
                    $row['value_num'] = $normalized;
                    break;

                case 'option':
                    $option = collect($attr['options'])->first(fn ($o) => (string) $o['id'] === (string) $text);
                    if ($option === null) {
                        $errors["attributes.{$id}"] = "{$attr['name']}: choose a value from the list.";
                        continue 2;
                    }
                    $row['option_id'] = $option['id'];
                    $row['value_text'] = $option['value'];
                    break;

                case 'boolean':
                case 'tristate':
                    $row['value_bool'] = in_array($text, [true, 1, '1', 'true', 'yes'], true);
                    break;

                case 'date':
                    $date = \DateTimeImmutable::createFromFormat('!Y-m-d', (string) $text);
                    if ($date === false) {
                        $errors["attributes.{$id}"] = "{$attr['name']}: enter a valid date.";
                        continue 2;
                    }
                    $row['value_date'] = $date->format('Y-m-d');
                    break;

                case 'url':
                    if (! preg_match('#^https?://#i', (string) $text)) {
                        $errors["attributes.{$id}"] = "{$attr['name']}: the link must start with http:// or https://.";
                        continue 2;
                    }
                    $row['value_text'] = mb_substr((string) $text, 0, 1000);
                    break;

                default:
                    $row['value_text'] = mb_substr((string) $text, 0, 1000);
            }

            $rows[$id] = $row;
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $rows;
    }

    /**
     * Replaces the values of the attributes in $schema; values of attributes
     * that are no longer assigned to the category are kept.
     *
     * @param list<array<string, mixed>> $schema
     * @param array<int, array<string, mixed>> $rows
     */
    public function save(int $itemId, array $schema, array $rows): void
    {
        $schemaIds = array_map(fn ($a) => (int) $a['id'], $schema);
        DB::table('inv_item_attribute_values')
            ->where('item_id', $itemId)
            ->whereIn('attribute_id', $schemaIds ?: [0])
            ->whereNotIn('attribute_id', array_keys($rows) ?: [0])
            ->delete();

        foreach ($rows as $attributeId => $row) {
            DB::table('inv_item_attribute_values')->upsert(
                [['item_id' => $itemId, 'attribute_id' => $attributeId] + $row + ['updated_at' => now()]],
                ['item_id', 'attribute_id'],
                ['value_text', 'value_num', 'value_bool', 'value_date', 'option_id', 'updated_at']
            );
        }
    }

    /** @return array<int, object> attribute_id => stored row */
    public function load(int $itemId): array
    {
        return DB::table('inv_item_attribute_values as v')
            ->leftJoin('inv_attribute_options as o', 'o.id', '=', 'v.option_id')
            ->where('v.item_id', $itemId)
            ->get(['v.attribute_id', 'v.value_text', 'v.value_num', 'v.value_bool', 'v.value_date', 'v.option_id', 'o.value as option'])
            ->keyBy('attribute_id')
            ->all();
    }

    /** Value as shown to people ("10k", "X7R", "Yes", "05/12/2026"). */
    public function display(array $attr, ?object $value): ?string
    {
        if ($value === null) {
            return $attr['data_type'] === 'tristate' ? 'No info' : null;
        }

        return match ($attr['data_type']) {
            'quantity' => $value->value_num !== null ? SiValue::format((float) $value->value_num, self::symbol($attr['unit'])) : $value->value_text,
            'option' => $value->option ?? $value->value_text,
            'boolean', 'tristate' => $value->value_bool ? 'Yes' : 'No',
            'date' => $value->value_date ? date((string) config('erp.date_format', 'd/m/Y'), strtotime((string) $value->value_date)) : null,
            'decimal', 'integer' => $value->value_num === null ? $value->value_text
                : (str_contains((string) $value->value_num, '.') ? rtrim(rtrim((string) $value->value_num, '0'), '.') : (string) $value->value_num) . self::symbol($attr['unit'] ?? ''),
            default => $value->value_text,
        };
    }

    /**
     * Name built again from the template (items with an automatic name only), e.g. after a cell edit
     * or when the way values are written changes.
     *
     * @param array<string, mixed> $schema CategorySchema::for() of the item's category
     */
    public function refreshName(int $itemId, array $schema): void
    {
        $item = DB::table('inv_items')->where('id', $itemId)->first();
        if ($item === null || ! $item->name_is_auto || $schema['name_template'] === null) {
            return;
        }
        $rows = [];
        foreach ($this->load($itemId) as $attrId => $v) {
            $rows[(int) $attrId] = [
                'value_text' => $v->option ?? $v->value_text, 'value_num' => $v->value_num,
                'value_bool' => $v->value_bool, 'value_date' => $v->value_date, 'option_id' => $v->option_id,
            ];
        }
        $name = $this->buildName($schema['name_template'], $schema['attributes'], $rows, (array) $item);
        if ($name !== null && $name !== $item->name) {
            DB::table('inv_items')->where('id', $itemId)->update(['name' => $name]);
        }
    }

    /** unit as a symbol: "Ohm" -> Ω, "deg C" -> °C, "u" -> µ */
    public static function symbol(?string $unit): string
    {
        $u = trim((string) $unit);

        return match (mb_strtolower($u)) {
            'ohm', 'ohms', 'r' => 'Ω',
            'degc', 'deg c', '°c', 'c°' => '°C',
            'percent', 'pct' => '%',
            default => $u,
        };
    }

    /** Value as put into the edit form. */
    public function formValue(array $attr, ?object $value): string|bool|null
    {
        if ($value === null) {
            return $attr['data_type'] === 'tristate' ? 'unknown' : '';
        }

        return match ($attr['data_type']) {
            'option' => $value->option_id ? (string) $value->option_id : '',
            'boolean' => (bool) $value->value_bool,
            'tristate' => $value->value_bool ? '1' : '0',
            'date' => (string) $value->value_date,
            'decimal', 'integer' => rtrim(rtrim((string) $value->value_num, '0'), '.'),
            default => (string) $value->value_text,
        };
    }

    /**
     * Automatic name from the template, or null when there is no template or
     * nothing to fill it with.
     *
     * @param list<array<string, mixed>>        $schema
     * @param array<int, array<string, mixed>>  $rows   parsed values (attribute_id => row)
     * @param array<string, mixed>              $item   core fields (manufacturer_id, package_id, ...)
     */
    public function buildName(?string $template, array $schema, array $rows, array $item): ?string
    {
        if ($template === null || trim($template) === '') {
            return null;
        }

        $lookup = fn (string $table, mixed $id): ?string => $id ? DB::table($table)->where('id', $id)->value('name') : null;
        $fields = [
            'part_number' => $item['part_number'] ?? null,
            'manufacturer' => $lookup('inv_manufacturers', $item['manufacturer_id'] ?? null),
            'package' => $lookup('inv_packages', $item['package_id'] ?? null),
            'mounting' => $lookup('inv_mounting_types', $item['mounting_type_id'] ?? null),
            'packing' => $lookup('inv_packing_types', $item['packing_type_id'] ?? null),
        ];

        $attributes = [];
        foreach ($schema as $attr) {
            $row = $rows[(int) $attr['id']] ?? null;
            if ($row === null) {
                continue;
            }
            $attributes[$attr['code']] = [
                'data_type' => $attr['data_type'],
                'unit' => $attr['unit'],
                'show_unit_in_name' => (bool) $attr['show_unit_in_name'],
                'name' => $attr['name'],
                'value_num' => $row['value_num'],
                'value_text' => $row['value_text'],
                'value_bool' => $row['value_bool'],
                'option' => $row['value_text'],
            ];
        }

        $name = $this->names->build($template, $fields, $attributes);

        return $name === '' ? null : $name;
    }
}
