<?php

namespace Tests\Unit\Inventory;

use Modules\Inventory\Support\ItemNameBuilder;
use PHPUnit\Framework\TestCase;

class ItemNameBuilderTest extends TestCase
{
    public function test_resistor_name(): void
    {
        $name = (new ItemNameBuilder())->build(
            'Resistor {resistance} {tolerance} {power} {package}',
            ['package' => '0402'],
            [
                'resistance' => ['data_type' => 'quantity', 'unit' => 'Ω', 'show_unit_in_name' => false, 'value_num' => 10000],
                'tolerance' => ['data_type' => 'decimal', 'unit' => '%', 'value_num' => '1.0000'],
                'power' => ['data_type' => 'quantity', 'unit' => 'W', 'value_num' => 0.125],
            ]
        );

        $this->assertSame('Resistor 10k 1% 125mW 0402', $name);
    }

    public function test_missing_values_disappear(): void
    {
        $name = (new ItemNameBuilder())->build(
            'Capacitor {capacitance} {voltage} {dielectric} {package}',
            ['package' => '0603'],
            [
                'capacitance' => ['data_type' => 'quantity', 'unit' => 'F', 'value_num' => 1e-7],
                'dielectric' => ['data_type' => 'option', 'option' => 'X7R'],
            ]
        );

        $this->assertSame('Capacitor 100nF X7R 0603', $name);
    }
}
