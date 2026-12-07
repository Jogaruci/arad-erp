<?php

namespace Tests\Unit\Inventory;

use InvalidArgumentException;
use Modules\Inventory\Support\SiValue;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class SiValueTest extends TestCase
{
    public static function parseCases(): array
    {
        return [
            ['10k', null, 10000], ['4k7', null, 4700], ['4R7', 'Ω', 4.7], ['2M2', null, 2.2e6],
            ['100nF', 'F', 1e-7], ['100n', 'F', 1e-7], ['47uF', 'F', 47e-6], ['4.7µF', 'F', 4.7e-6],
            ['22pF', 'F', 22e-12], ['125mW', 'W', 0.125], ['0,125W', 'W', 0.125], ['10 kΩ', 'Ω', 10000],
        ];
    }

    #[DataProvider('parseCases')]
    public function test_parse(string $input, ?string $unit, float $expected): void
    {
        $this->assertEqualsWithDelta($expected, SiValue::parse($input, $unit), abs($expected) * 1e-9);
    }

    public static function formatCases(): array
    {
        return [
            [10000, '', '10k'], [4700, '', '4.7k'], [0.125, 'W', '125mW'], [1e-7, 'F', '100nF'],
            [2.2e6, '', '2.2M'], [50, 'V', '50V'], [999.9999, '', '1k'], [22e-12, 'F', '22pF'],
            [1.5e-3, 'F', '1500µF'], [1e-2, 'F', '10000µF'], [0.47, 'F', '0.47F'], [5.5, 'F', '5.5F'], [4.7e-6, 'F', '4.7µF'],
        ];
    }

    #[DataProvider('formatCases')]
    public function test_format(float $value, string $unit, string $expected): void
    {
        $this->assertSame($expected, SiValue::format($value, $unit));
    }

    public function test_invalid_value_throws(): void
    {
        $this->expectException(InvalidArgumentException::class);
        SiValue::parse('abc');
    }
}
