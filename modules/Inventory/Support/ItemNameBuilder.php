<?php

declare(strict_types=1);

namespace Modules\Inventory\Support;

use Modules\Inventory\Services\ItemAttributes;

/**
 * Builds an item name from a category template, e.g.
 *
 *   template: 'Resistor {resistance} {tolerance} {power} {package}'
 *   result:   'Resistor 10k 1% 125mW 0402'
 *
 * Placeholders are attribute codes or built-in fields
 * (package, manufacturer, part_number, mounting, packing).
 * Empty placeholders disappear together with their extra spaces.
 * This class is pure PHP: values are passed in, nothing is loaded here.
 */
final class ItemNameBuilder
{
    /**
     * @param array<string, string|null> $fields      built-in fields: ['package' => '0402', ...]
     * @param array<string, array{
     *     data_type: string,
     *     unit?: string|null,
     *     show_unit_in_name?: bool,
     *     name?: string,
     *     value_num?: float|int|string|null,
     *     value_text?: string|null,
     *     value_bool?: bool|null,
     *     option?: string|null
     * }> $attributes  keyed by attribute code
     */
    public function build(string $template, array $fields, array $attributes): string
    {
        $result = preg_replace_callback('/\{([a-z][a-z0-9_]*)\}/', function (array $m) use ($fields, $attributes): string {
            $key = $m[1];

            if (array_key_exists($key, $attributes)) {
                return $this->formatAttribute($attributes[$key]);
            }

            return trim((string) ($fields[$key] ?? ''));
        }, $template) ?? $template;

        return trim((string) preg_replace('/\s{2,}/u', ' ', $result));
    }

    /** @param array<string, mixed> $a */
    public function formatAttribute(array $a): string
    {
        $unit = (string) ($a['unit'] ?? '');
        $showUnit = (bool) ($a['show_unit_in_name'] ?? true);

        switch ($a['data_type']) {
            case 'quantity':
                if (isset($a['value_num']) && $a['value_num'] !== '') {
                    return SiValue::format((float) $a['value_num'], $showUnit ? $unit : '', 3, ItemAttributes::symbol($unit));
                }

                return trim((string) ($a['value_text'] ?? ''));

            case 'integer':
            case 'decimal':
                if (! isset($a['value_num']) || $a['value_num'] === '') {
                    return '';
                }
                $n = rtrim(rtrim(number_format((float) $a['value_num'], 4, '.', ''), '0'), '.');

                return $n . ($showUnit ? $unit : '');

            case 'option':
                return trim((string) ($a['option'] ?? ''));

            case 'boolean':
                return ! empty($a['value_bool']) ? (string) ($a['name'] ?? '') : '';

            default:
                return trim((string) ($a['value_text'] ?? ''));
        }
    }
}
