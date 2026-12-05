<?php

namespace Tests\Unit\Inventory;

use Modules\Inventory\Import\NameParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class NameParserTest extends TestCase
{
    public static function names(): array
    {
        return [
            ['Resistor 1.5k/5% 333mW 0603 (V)', ['resistance' => '1.5k', 'power' => '333m', 'tolerance' => '5'], 'SMD', '0603'],
            ['Resistor 47 Ohm/1% 0603', ['resistance' => '47', 'tolerance' => '1'], 'SMD', '0603'],
            ['Resistor 4k7 0603', ['resistance' => '4.7k'], 'SMD', '0603'],
            ['Capacitor ceramic 100nF/50V X7R ±10% 0805 (V)', ['capacitance' => '100n', 'voltage' => '50', 'dielectric' => 'X7R', 'tolerance' => '10'], 'SMD', '0805'],
            ['Capacitor ceramic 330pF/100V NP0 5% 0603', ['capacitance' => '330p', 'voltage' => '100', 'dielectric' => 'C0G/NP0', 'tolerance' => '5'], 'SMD', '0603'],
            ['Inductor 4.7uH 700mA 0805', ['inductance' => '4.7u', 'current' => '700m'], 'SMD', '0805'],
        ];
    }

    #[DataProvider('names')]
    public function test_parse(string $name, array $attributes, ?string $mounting, ?string $package): void
    {
        $r = NameParser::parse($name);
        $this->assertEquals($attributes, $r['attributes']);
        $this->assertSame($mounting, $r['mounting']);
        $this->assertSame($package, $r['package']);
    }

    public function test_clean_name_removes_verification_marks(): void
    {
        $this->assertSame('Battery holder 18650 TH', NameParser::cleanName('Battery holder 18650 TH (V)'));
        $this->assertSame('Expander AMB-10I-AC', NameParser::cleanName('Expander AMB-10I-AC (V1)'));
    }
}
