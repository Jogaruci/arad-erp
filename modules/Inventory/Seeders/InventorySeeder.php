<?php

declare(strict_types=1);

namespace Modules\Inventory\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Starting data for the Inventory module. Idempotent: existing rows are kept,
 * so it is safe to run again. Everything here can be changed later in
 * Inventory > Settings.
 */
final class InventorySeeder extends Seeder
{
    private const ICON_CHIP = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><rect x="6" y="6" width="12" height="12" rx="1.5"/><path d="M9 2v4M15 2v4M9 18v4M15 18v4M2 9h4M2 15h4M18 9h4M18 15h4"/></svg>';

    private const ICON_BOX = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><path d="M3 7l9-4 9 4-9 4-9-4z"/><path d="M3 7v10l9 4 9-4V7"/><path d="M12 11v10"/></svg>';

    private const ICON_ASSET = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><rect x="3" y="4" width="18" height="12" rx="1.5"/><path d="M8 20h8M12 16v4"/></svg>';

    public function run(): void
    {
        DB::transaction(function (): void {
            $this->dictionaries();
            $this->labelTemplate();
            $this->warehouse();
            $sections = $this->sections();
            $categories = $this->categories($sections);
            $attributes = $this->attributes();
            $this->assignments($sections, $categories, $attributes);
            $this->fieldLayouts($sections);
        });
    }

    private function dictionaries(): void
    {
        DB::table('inv_units')->insertOrIgnore([
            ['code' => 'PCS', 'name' => 'Pieces', 'decimals' => 0, 'sort' => 1],
            ['code' => 'MM', 'name' => 'Millimetres', 'decimals' => 1, 'sort' => 2],
            ['code' => 'M', 'name' => 'Metres', 'decimals' => 3, 'sort' => 3],
            ['code' => 'KG', 'name' => 'Kilograms', 'decimals' => 3, 'sort' => 4],
        ]);

        $this->names('inv_mounting_types', ['TH', 'SMD', 'Cable', 'Other']);
        $this->names('inv_packing_types', ['Reel', 'Cut Tape', 'Tube', 'Tray', 'Bag', 'Box', 'Bulk']);
        $this->names('inv_packages', [
            '0201', '0402', '0603', '0805', '1206', '1210', '2010', '2512',
            'SOD-123', 'SOD-323', 'SMA', 'SMB', 'SMC', 'MELF', 'MiniMELF',
            'SOT-23', 'SOT-23-5', 'SOT-23-6', 'SOT-89', 'SOT-223', 'TO-252', 'TO-263',
            'SOIC-8', 'SOIC-14', 'SOIC-16', 'TSSOP-14', 'TSSOP-20', 'MSOP-8',
            'QFN-16', 'QFN-20', 'QFN-32', 'QFN-48', 'LQFP-32', 'LQFP-48', 'LQFP-64', 'LQFP-100', 'BGA',
            'DO-35', 'DO-41', 'TO-92', 'TO-220', 'TO-247', 'DIP-8', 'DIP-14', 'DIP-16', 'DIP-28',
            'Radial', 'Axial', 'Other',
        ]);
    }

    /** @param list<string> $names */
    private function names(string $table, array $names): void
    {
        foreach ($names as $i => $name) {
            $exists = DB::table($table)->whereRaw('lower(name) = lower(?)', [$name])->exists();
            if (! $exists) {
                DB::table($table)->insert(['name' => $name, 'sort' => ($i + 1) * 10]);
            }
        }
    }

    private function labelTemplate(): void
    {
        if (DB::table('inv_label_templates')->exists()) {
            return;
        }

        // TSC TE210: 203 dpi, label 100 x 25 mm = 800 x 200 dots, language TSPL.
        DB::table('inv_label_templates')->insert([
            'name' => 'Default 100x25 (name first)',
            'width_mm' => 100,
            'height_mm' => 25,
            'dpi' => 203,
            'printer_language' => 'tspl',
            'is_default' => true,
            'layout' => json_encode([
                'elements' => [
                    ['field' => 'name', 'x' => 16, 'y' => 12, 'font' => 'large', 'bold' => true, 'max_width' => 600],
                    ['field' => 'code', 'x' => 16, 'y' => 80, 'font' => 'medium'],
                    ['field' => 'part_number', 'x' => 16, 'y' => 120, 'font' => 'small'],
                    ['field' => 'manufacturer', 'x' => 16, 'y' => 152, 'font' => 'small'],
                    ['field' => 'code', 'type' => 'qrcode', 'x' => 640, 'y' => 20, 'size' => 6],
                ],
            ]),
        ]);

        DB::table('inv_label_templates')->insert([
            'name' => 'Code first 100x25',
            'width_mm' => 100,
            'height_mm' => 25,
            'dpi' => 203,
            'printer_language' => 'tspl',
            'is_default' => false,
            'layout' => json_encode([
                'elements' => [
                    ['field' => 'code', 'x' => 16, 'y' => 12, 'font' => 'large', 'bold' => true],
                    ['field' => 'name', 'x' => 16, 'y' => 80, 'font' => 'medium', 'max_width' => 600],
                    ['field' => 'part_number', 'x' => 16, 'y' => 130, 'font' => 'small'],
                    ['field' => 'code', 'type' => 'qrcode', 'x' => 640, 'y' => 20, 'size' => 6],
                ],
            ]),
        ]);
    }

    private function warehouse(): void
    {
        if (! DB::table('inv_warehouses')->exists()) {
            DB::table('inv_warehouses')->insert([
                'code' => 'MAIN', 'name' => 'Main Warehouse', 'is_default' => true, 'sort' => 10,
            ]);
        }
    }

    /** @return array<string, int> section code => id */
    private function sections(): array
    {
        $rows = [
            ['code' => 'components', 'name' => 'Components', 'icon_svg' => self::ICON_CHIP, 'sort' => 10],
            ['code' => 'finished_products', 'name' => 'Finished Products', 'icon_svg' => self::ICON_BOX, 'sort' => 20],
            ['code' => 'assets', 'name' => 'Assets', 'icon_svg' => self::ICON_ASSET, 'sort' => 30],
        ];
        DB::table('inv_sections')->insertOrIgnore($rows);

        return DB::table('inv_sections')->pluck('id', 'code')->all();
    }

    /**
     * @param array<string, int> $sections
     * @return array<string, int> "Parent/Child" => id
     */
    private function categories(array $sections): array
    {
        $tree = [
            'components' => [
                'Electronic Components' => ['Resistors', 'Capacitors', 'Integrated Circuits', 'Diodes'],
                'Mechanical Parts' => ['Enclosures', 'Screws', 'Mounts'],
                'Packaging' => ['Labels', 'Bags', 'Boxes'],
            ],
            'finished_products' => [
                'Finished Products' => ['Products', 'Boards', 'Accessories'],
            ],
            'assets' => [
                'Equipment' => ['Machines', 'Computers', 'Other Equipment'],
            ],
        ];

        $ids = [];
        foreach ($tree as $sectionCode => $parents) {
            $sort = 0;
            foreach ($parents as $parent => $children) {
                $parentId = $this->category($sections[$sectionCode], null, $parent, $sort += 10);
                $ids[$parent] = $parentId;
                $childSort = 0;
                foreach ($children as $child) {
                    $ids["{$parent}/{$child}"] = $this->category($sections[$sectionCode], $parentId, $child, $childSort += 10);
                }
            }
        }

        return $ids;
    }

    private function category(int $sectionId, ?int $parentId, string $name, int $sort): int
    {
        $id = DB::table('inv_categories')
            ->where('section_id', $sectionId)
            ->where('parent_id', $parentId)
            ->whereRaw('lower(name) = lower(?)', [$name])
            ->whereNull('deleted_at')
            ->value('id');

        // path/depth are set by the database trigger; placeholders satisfy NOT NULL
        return $id ?? DB::table('inv_categories')->insertGetId([
            'section_id' => $sectionId, 'parent_id' => $parentId, 'name' => $name, 'sort' => $sort,
            'path' => '0', 'depth' => 0,
        ]);
    }

    /** @return array<string, int> attribute code => id */
    private function attributes(): array
    {
        $defs = [
            // code, name, type, unit, show unit in name, options
            ['resistance', 'Resistance', 'quantity', 'Ω', false, []],
            ['capacitance', 'Capacitance', 'quantity', 'F', true, []],
            ['inductance', 'Inductance', 'quantity', 'H', true, []],
            ['tolerance', 'Tolerance', 'decimal', '%', true, []],
            ['power', 'Power', 'quantity', 'W', true, []],
            ['voltage', 'Voltage', 'quantity', 'V', true, []],
            ['current', 'Current', 'quantity', 'A', true, []],
            ['forward_voltage', 'Forward Voltage', 'quantity', 'V', true, []],
            ['dielectric', 'Dielectric', 'option', null, true, ['C0G/NP0', 'X5R', 'X7R', 'X7S', 'Y5V', 'Electrolytic', 'Tantalum', 'Polymer', 'Film']],
            ['temp_coefficient', 'Temperature Coefficient', 'text', 'ppm/°C', true, []],
            ['diode_type', 'Diode Type', 'option', null, true, ['Rectifier', 'Schottky', 'Zener', 'TVS', 'Signal', 'LED', 'Bridge']],
            ['ic_function', 'Function', 'text', null, true, []],
            ['material', 'Material', 'text', null, true, []],
            ['dimensions', 'Dimensions', 'text', 'mm', true, []],
            ['hardware_revision', 'Hardware Revision', 'text', null, true, []],
            ['firmware_version', 'Firmware Version', 'text', null, true, []],
            ['serial_number', 'Serial Number', 'text', null, true, []],
            ['purchase_date', 'Purchase Date', 'date', null, true, []],
            ['warranty_until', 'Warranty Until', 'date', null, true, []],
            ['assigned_to', 'Assigned To', 'text', null, true, []],
            ['next_service_date', 'Next Service Date', 'date', null, true, []],
        ];

        foreach ($defs as [$code, $name, $type, $unit, $showUnit, $options]) {
            DB::table('inv_attribute_definitions')->insertOrIgnore([
                'code' => $code, 'name' => $name, 'data_type' => $type,
                'unit' => $unit, 'show_unit_in_name' => $showUnit,
            ]);
            $id = DB::table('inv_attribute_definitions')->where('code', $code)->value('id');
            foreach ($options as $i => $value) {
                $exists = DB::table('inv_attribute_options')
                    ->where('attribute_id', $id)->whereRaw('lower(value) = lower(?)', [$value])->exists();
                if (! $exists) {
                    DB::table('inv_attribute_options')->insert(['attribute_id' => $id, 'value' => $value, 'sort' => ($i + 1) * 10]);
                }
            }
        }

        return DB::table('inv_attribute_definitions')->pluck('id', 'code')->all();
    }

    /**
     * @param array<string, int> $sections
     * @param array<string, int> $categories
     * @param array<string, int> $attributes
     */
    private function assignments(array $sections, array $categories, array $attributes): void
    {
        $byCategory = [
            'Electronic Components/Resistors' => [
                'template' => 'Resistor {resistance} {tolerance} {power} {package}',
                'attributes' => ['resistance' => true, 'tolerance' => false, 'power' => false, 'temp_coefficient' => false],
            ],
            'Electronic Components/Capacitors' => [
                'template' => 'Capacitor {capacitance} {voltage} {dielectric} {tolerance} {package}',
                'attributes' => ['capacitance' => true, 'voltage' => false, 'dielectric' => false, 'tolerance' => false],
            ],
            'Electronic Components/Diodes' => [
                'template' => 'Diode {diode_type} {voltage} {current} {package}',
                'attributes' => ['diode_type' => true, 'voltage' => false, 'current' => false, 'forward_voltage' => false],
            ],
            'Electronic Components/Integrated Circuits' => [
                'template' => '{part_number} {ic_function} {package}',
                'attributes' => ['ic_function' => false],
            ],
            'Mechanical Parts' => [
                'template' => null,
                'attributes' => ['material' => false, 'dimensions' => false],
            ],
            'Finished Products/Boards' => [
                'template' => null,
                'attributes' => ['hardware_revision' => false, 'firmware_version' => false],
            ],
            'Finished Products/Products' => [
                'template' => null,
                'attributes' => ['hardware_revision' => false, 'firmware_version' => false],
            ],
        ];

        foreach ($byCategory as $path => $config) {
            $categoryId = $categories[$path];
            if ($config['template'] !== null) {
                DB::table('inv_categories')->where('id', $categoryId)->whereNull('name_template')
                    ->update(['name_template' => $config['template']]);
            }
            $sort = 0;
            foreach ($config['attributes'] as $code => $required) {
                DB::table('inv_attribute_assignments')->insertOrIgnore([
                    'category_id' => $categoryId, 'attribute_id' => $attributes[$code],
                    'is_required' => $required, 'is_filter' => true, 'sort' => $sort += 10,
                ]);
            }
        }

        // SMD resistors and capacitors come on a reel by default
        $reel = DB::table('inv_packing_types')->whereRaw('lower(name) = ?', ['reel'])->value('id');
        if ($reel) {
            DB::table('inv_categories')
                ->whereIn('id', [$categories['Electronic Components/Resistors'], $categories['Electronic Components/Capacitors']])
                ->whereNull('smd_packing_type_id')
                ->update(['smd_packing_type_id' => $reel]);
        }

        // Assets: the same fields for every asset category
        $sort = 0;
        foreach (['serial_number', 'purchase_date', 'warranty_until', 'assigned_to', 'next_service_date'] as $code) {
            DB::table('inv_attribute_assignments')->insertOrIgnore([
                'section_id' => $sections['assets'], 'attribute_id' => $attributes[$code],
                'is_required' => false, 'show_in_list' => $code === 'assigned_to', 'sort' => $sort += 10,
            ]);
        }
    }

    /** Built-in fields that make no sense for some sections are hidden there. */
    private function fieldLayouts(array $sections): void
    {
        $hidden = fn (array $fields): string => json_encode(
            array_fill_keys($fields, ['visible' => false])
        );

        DB::table('inv_field_layouts')->insertOrIgnore([
            'section_id' => $sections['assets'],
            'fields' => $hidden([
                'part_number', 'rohs', 'package_id', 'mounting_type_id', 'packing_type_id', 'msl',
                'is_esd_sensitive', 'lifecycle', 'min_stock', 'reorder_qty', 'is_assembly',
                'is_preferred', 'hs_code', 'datasheet_url',
            ]),
        ]);
        DB::table('inv_field_layouts')->insertOrIgnore([
            'section_id' => $sections['finished_products'],
            'fields' => $hidden(['msl', 'mounting_type_id']),
        ]);
    }
}
