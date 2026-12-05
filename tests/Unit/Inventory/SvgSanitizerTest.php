<?php

namespace Tests\Unit\Inventory;

use InvalidArgumentException;
use Modules\Inventory\Support\SvgSanitizer;
use PHPUnit\Framework\TestCase;

class SvgSanitizerTest extends TestCase
{
    public function test_removes_scripts_and_event_handlers(): void
    {
        $clean = SvgSanitizer::clean('<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"><script>alert(2)</script><path d="M1 1" onclick="x"/></svg>');

        $this->assertStringNotContainsString('script', $clean);
        $this->assertStringNotContainsString('onload', $clean);
        $this->assertStringNotContainsString('onclick', $clean);
        $this->assertStringContainsString('<path d="M1 1"/>', $clean);
    }

    public function test_rejects_non_svg_and_doctype(): void
    {
        $this->expectException(InvalidArgumentException::class);
        SvgSanitizer::clean('<!DOCTYPE svg [<!ENTITY x SYSTEM "file:///etc/passwd">]><svg>&x;</svg>');
    }

    public function test_empty_icon_is_null(): void
    {
        $this->assertNull(SvgSanitizer::clean('  '));
    }
}
