<?php

namespace Tests\Unit;

use matrix\web\RememberMe;
use PHPUnit\Framework\TestCase;

class RememberMeTest extends TestCase {

    private $subject;
    private $folder;

    protected function setUp(): void {
        $this->subject = new class() {

            use RememberMe;

            public $cookies = [];

            protected function getTokenName() {
                return 'matrix-m';
            }

            private function setToken($value, $expires = 86400 * 365) {
                $this->cookies[] = [$value, $expires];
            }

            public function callForget() {
                return $this->forget();
            }

            public function callRecall() {
                return $this->recall();
            }

            public function callRemember($who) {
                $this->remember($who);
            }

        };

        $this->folder = APP_DATA . 'matrix-m';

        exec('rm -rf ' . escapeshellarg($this->folder));
        unset($_COOKIE['matrix-m']);
    }

    protected function tearDown(): void {
        unset($_COOKIE['matrix-m']);
    }

    private function tokens() {
        return array_map('basename', glob($this->folder . '/*'));
    }

    private function victim($relative, $content) {
        $file = APP_DATA . $relative;

        if (!is_dir(dirname($file))) {
            mkdir(dirname($file), 0700, true);
        }

        file_put_contents($file, $content);

        return $file;
    }

    private static function malformedCookies() {
        return [
            '../victim.json',
            '../../victim.json',
            '/victim.json',
            "../victim.json\0",
            str_repeat('A', 64),
            str_repeat('a', 65),
            str_repeat('a', 63),
            str_repeat('g', 64),
            '',
            sha1('x'),
        ];
    }

    public function testForgetIgnoresMalformedCookie() {
        $victim = $this->victim('victim.json', '{"id":1}');

        foreach (self::malformedCookies() as $cookie) {
            $this->subject->cookies = [];
            $_COOKIE['matrix-m'] = $cookie;

            $this->assertFalse($this->subject->callForget(), json_encode($cookie));
            $this->assertFileExists($victim);
            $this->assertCount(1, $this->subject->cookies);
            $this->assertSame('0', $this->subject->cookies[0][0]);
            $this->assertLessThan(0, $this->subject->cookies[0][1]);
        }
    }

    public function testRecallIgnoresMalformedCookie() {
        $victim = $this->victim('victim.json', '{"id":1,"password":null}');

        foreach (self::malformedCookies() as $cookie) {
            $_COOKIE['matrix-m'] = $cookie;

            $this->assertNull($this->subject->callRecall(), json_encode($cookie));
            $this->assertFileExists($victim);
            $this->assertSame([], $this->tokens());
        }
    }

    public function testTrailingNewlineStaysInsideTokenFolder() {
        $this->subject->callRemember(['id' => 42, 'password' => 'HASH']);
        $token = $this->tokens()[0];
        $_COOKIE['matrix-m'] = "{$token}\n";

        $this->assertNull($this->subject->callRecall());
        $this->subject->callForget();
        $this->assertSame([$token], $this->tokens());
    }

    public function testRecallCannotReachSiblingTokenFolder() {
        $victim = $this->victim('files/2026/abc', '{"id":7,"password":null}');
        $_COOKIE['matrix-m'] = '../files/2026/abc';

        $this->assertNull($this->subject->callRecall());
        $this->assertFileExists($victim);
    }

    public function testNonStringCookieIsRejected() {
        foreach ([['x'], ['a' => str_repeat('a', 64)], 123] as $cookie) {
            $this->subject->cookies = [];
            $_COOKIE['matrix-m'] = $cookie;

            $this->assertNull($this->subject->callRecall());
            $this->assertFalse($this->subject->callForget());
            $this->assertSame('0', $this->subject->cookies[0][0]);
        }
    }

    public function testMissingCookieDoesNothing() {
        $this->assertNull($this->subject->callRecall());
        $this->assertFalse($this->subject->callForget());
        $this->assertSame([], $this->subject->cookies);
    }

    public function testRememberCreatesRandom64HexTokenWithOnlyIdAndPassword() {
        $this->subject->callRemember(['id' => 42, 'password' => 'HASH', 'mobile' => '0912345678', 'email' => 'a@b.c']);
        $this->subject->callRemember(['id' => 42, 'password' => 'HASH']);

        $tokens = $this->tokens();

        $this->assertCount(2, $tokens);
        $this->assertNotSame($tokens[0], $tokens[1]);

        foreach ($tokens as $token) {
            $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $token);
            $this->assertSame(['id' => 42, 'password' => 'HASH'], json_decode(file_get_contents("{$this->folder}/{$token}"), true));
        }

        $this->assertEqualsCanonicalizing($tokens, array_column($this->subject->cookies, 0));
    }

    public function testRoundTripRotatesToken() {
        $this->subject->callRemember(['id' => 42, 'password' => 'HASH']);
        $first = $this->tokens()[0];
        $_COOKIE['matrix-m'] = $first;

        $who = $this->subject->callRecall();

        $this->assertSame(['id' => 42, 'password' => 'HASH'], $who);
        $this->assertFileDoesNotExist("{$this->folder}/{$first}");
        $this->assertCount(1, $this->tokens());
        $this->assertNotSame($first, $this->tokens()[0]);
        $this->assertSame($this->tokens()[0], end($this->subject->cookies)[0]);
    }

    public function testForgetDeletesValidToken() {
        $this->subject->callRemember(['id' => 42, 'password' => 'HASH']);
        $_COOKIE['matrix-m'] = $this->tokens()[0];

        $this->assertTrue($this->subject->callForget());
        $this->assertSame([], $this->tokens());
        $this->assertSame('0', end($this->subject->cookies)[0]);
    }

    public function testRecallOfUnknownTokenClearsCookie() {
        $_COOKIE['matrix-m'] = str_repeat('f', 64);

        $this->assertNull($this->subject->callRecall());
        $this->assertSame('0', end($this->subject->cookies)[0]);
    }

    public function testRecallRejectsTokenFileWithoutId() {
        mkdir($this->folder, 0700, true);

        foreach (['{"password":null}', '"string"', '42', 'not json'] as $content) {
            $token = bin2hex(random_bytes(32));
            file_put_contents("{$this->folder}/{$token}", $content);
            $_COOKIE['matrix-m'] = $token;

            $this->assertNull($this->subject->callRecall());
            $this->assertFileExists("{$this->folder}/{$token}");
        }
    }

    public function testLegacy40HexTokenFileIsNotAccepted() {
        mkdir($this->folder, 0700, true);
        $legacy = sha1('legacy');
        file_put_contents("{$this->folder}/{$legacy}", '{"id":42,"password":"HASH"}');
        $_COOKIE['matrix-m'] = $legacy;

        $this->assertNull($this->subject->callRecall());
        $this->assertFalse($this->subject->callForget());
        $this->assertFileExists("{$this->folder}/{$legacy}");
    }

}
