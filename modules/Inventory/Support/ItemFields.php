<?php

declare(strict_types=1);

namespace Modules\Inventory\Support;

/**
 * Built-in item fields (columns of inv_items). Used by the edit form, the
 * attribute window, field layouts (hide per section/category) and list columns.
 */
final class ItemFields
{
    /** key => [label, type] ; types: text, textarea, number, integer, bool, select, readonly */
    public const FIELDS = [
        'code' => ['Code', 'readonly'],
        'name' => ['Name', 'text'],
        'description' => ['Description', 'textarea'],
        'manufacturer_id' => ['Manufacturer', 'select'],
        'part_number' => ['Part Number', 'text'],
        'rohs' => ['RoHS', 'select'],
        'package_id' => ['Package', 'select'],
        'mounting_type_id' => ['Mounting', 'select'],
        'packing_type_id' => ['Packing', 'select'],
        'pack_quantity' => ['Quantity per package', 'number'],
        'production_moq' => ['Production MOQ', 'number'],
        'unit_code' => ['Unit', 'select'],
        'status' => ['Status', 'select'],
        'lifecycle' => ['Lifecycle', 'select'],
        'msl' => ['MSL', 'select'],
        'is_esd_sensitive' => ['ESD sensitive', 'bool'],
        'min_stock' => ['Minimum stock', 'number'],
        'reorder_qty' => ['Reorder quantity', 'number'],
        'lead_time_days' => ['Lead time (days)', 'integer'],
        'hs_code' => ['HS code', 'text'],
        'country_of_origin' => ['Country of origin', 'text'],
        'weight_g' => ['Weight (g)', 'number'],
        'barcode' => ['Barcode', 'text'],
        'datasheet_url' => ['Datasheet URL', 'text'],
        'is_assembly' => ['Enable Assembly (BOM)', 'bool'],
        'is_preferred' => ['Preferred', 'bool'],
        'comment' => ['Comment', 'textarea'],
    ];

    /** Fields that can never be hidden. */
    public const ALWAYS_VISIBLE = ['code', 'name', 'status'];

    /** Fixed choices of select fields that are not dictionaries. */
    public const CHOICES = [
        'rohs' => ['unknown' => 'No info', 'yes' => 'Yes', 'no' => 'No'],
        'status' => ['active' => 'Active', 'inactive' => 'Inactive'],
        'lifecycle' => ['unknown' => 'Unknown', 'active' => 'Active', 'nrnd' => 'NRND', 'eol' => 'EOL', 'obsolete' => 'Obsolete'],
        'msl' => ['1' => '1', '2' => '2', '2a' => '2a', '3' => '3', '4' => '4', '5' => '5', '5a' => '5a', '6' => '6'],
    ];

    /** Optional list columns (besides the default Code, icon, Name, Part No., Category, Image). */
    public const LIST_COLUMNS = [
        'manufacturer' => 'Manufacturer',
        'package' => 'Package',
        'mounting' => 'Mounting',
        'packing' => 'Packing',
        'pack_quantity' => 'Qty / package',
        'rohs' => 'RoHS',
        'stock' => 'Stock',
        'min_stock' => 'Min. stock',
        'unit' => 'Unit',
        'lifecycle' => 'Lifecycle',
        'status' => 'Status',
    ];

    /** @return list<array{key: string, label: string, type: string}> */
    public static function definitions(): array
    {
        $result = [];
        foreach (self::FIELDS as $key => [$label, $type]) {
            $result[] = ['key' => $key, 'label' => $label, 'type' => $type];
        }

        return $result;
    }
}
