<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

class TrailingNewlineTest extends TestCase {

    public function testValidationPatternsRejectTrailingNewline() {
        $cases = [
            'frontend.mobile-pattern' => '0912345678',
            'frontend.password-pattern' => 'abc123',
        ];

        foreach ($cases as $token => $value) {
            $pattern = cfg($token);

            $this->assertSame(1, preg_match($pattern, $value), $token);
            $this->assertSame(0, preg_match($pattern, "{$value}\n"), $token);
        }
    }

    public function testTaiwanIdChecksRejectTrailingNewline() {
        $cases = [
            'is_tw_id' => 'A123456789',
            'is_tw_tax_id' => '04595257',
        ];

        foreach ($cases as $name => $value) {
            $check = load_resource("include/fn/{$name}.php");

            $this->assertTrue($check($value), $name);
            $this->assertFalse($check("{$value}\n"), $name);
        }
    }

}
