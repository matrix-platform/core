<?php

namespace Tests\Unit;

use matrix\utility\ValueObject;
use matrix\web\Verification;
use PHPUnit\Framework\TestCase;

class CsrfTest extends TestCase {

    private $server;
    private $cookie;

    protected function setUp(): void {
        $this->server = $_SERVER;
        $this->cookie = $_COOKIE;
    }

    protected function tearDown(): void {
        $_SERVER = $this->server;
        $_COOKIE = $this->cookie;
    }

    private function request($server, $cookie = []) {
        $_SERVER = $server + ['HTTP_HOST' => 'shop.example.com'];
        $_COOKIE = $cookie;
    }

    private function verifier($method) {
        return (new class() {

            use ValueObject, Verification;

            public function __construct() {
                $this->values = [];
            }

        })->method($method);
    }

    private function uploader() {
        return (require APP_HOME . 'controller/backend/file/upload-file.php')->method('POST');
    }

    public function testVerifyAcceptsMatchingHeaderAndCookie() {
        $this->request(['HTTP_MATRIX_TOKEN' => 'abc123'], ['matrix-token' => 'abc123']);

        $this->assertTrue($this->verifier('POST')->verify());
    }

    public function testVerifyRejectsInvalidTokens() {
        $cases = [
            'mismatch' => [['HTTP_MATRIX_TOKEN' => 'abc123'], ['matrix-token' => 'abc124']],
            'prefix only' => [['HTTP_MATRIX_TOKEN' => 'abc'], ['matrix-token' => 'abc123']],
            'header only' => [['HTTP_MATRIX_TOKEN' => 'abc123'], []],
            'cookie only' => [[], ['matrix-token' => 'abc123']],
            'both empty' => [['HTTP_MATRIX_TOKEN' => ''], ['matrix-token' => '']],
            'both missing' => [[], []],
            'array cookie' => [['HTTP_MATRIX_TOKEN' => 'x'], ['matrix-token' => ['x']]],
            'numeric loose equality' => [['HTTP_MATRIX_TOKEN' => '1e3'], ['matrix-token' => '1000']],
            'case differs' => [['HTTP_MATRIX_TOKEN' => 'ABC'], ['matrix-token' => 'abc']],
        ];

        foreach ($cases as $label => list($server, $cookie)) {
            $this->request($server, $cookie);
            $this->assertFalse($this->verifier('POST')->verify(), $label);
        }
    }

    public function testVerifySkipsNonPostRequests() {
        $this->request([]);

        $this->assertTrue($this->verifier('GET')->verify());
    }

    public function testUploadAcceptsAjaxToken() {
        $this->request(['HTTP_MATRIX_TOKEN' => 't', 'HTTP_ORIGIN' => 'https://evil.com'], ['matrix-token' => 't']);

        $this->assertTrue($this->uploader()->verify());
    }

    public function testUploadAcceptsSameSiteSource() {
        $cases = [
            'same origin' => ['HTTP_ORIGIN' => 'https://shop.example.com'],
            'origin case differs' => ['HTTP_ORIGIN' => 'https://SHOP.example.com'],
            'host case differs' => ['HTTP_ORIGIN' => 'https://shop.example.com', 'HTTP_HOST' => 'Shop.Example.com'],
            'http scheme' => ['HTTP_ORIGIN' => 'http://shop.example.com'],
            'referer only' => ['HTTP_REFERER' => 'https://shop.example.com/backend/page/'],
            'empty origin, same referer' => ['HTTP_ORIGIN' => '', 'HTTP_REFERER' => 'https://shop.example.com/'],
            'same host with port' => ['HTTP_ORIGIN' => 'http://localhost:8080', 'HTTP_HOST' => 'localhost:8080'],
            'ipv6 host' => ['HTTP_ORIGIN' => 'http://[::1]:8080', 'HTTP_HOST' => '[::1]:8080'],
        ];

        foreach ($cases as $label => $server) {
            $this->request($server);
            $this->assertTrue($this->uploader()->verify(), $label);
        }
    }

    public function testUploadRejectsCrossSiteSource() {
        $cases = [
            'cross-site origin' => ['HTTP_ORIGIN' => 'https://evil.com'],
            'suffix trick' => ['HTTP_ORIGIN' => 'https://shop.example.com.evil.com'],
            'prefix trick' => ['HTTP_ORIGIN' => 'https://evilshop.example.com'],
            'subdomain' => ['HTTP_ORIGIN' => 'https://a.shop.example.com'],
            'userinfo trick' => ['HTTP_ORIGIN' => 'https://shop.example.com@evil.com'],
            'evil origin with same referer' => ['HTTP_ORIGIN' => 'https://evil.com', 'HTTP_REFERER' => 'https://shop.example.com/'],
            'origin null' => ['HTTP_ORIGIN' => 'null'],
            'origin null with same referer' => ['HTTP_ORIGIN' => 'null', 'HTTP_REFERER' => 'https://shop.example.com/'],
            'other port' => ['HTTP_ORIGIN' => 'http://localhost:9999', 'HTTP_HOST' => 'localhost:8080'],
            'port added' => ['HTTP_ORIGIN' => 'https://shop.example.com:8443'],
            'port missing' => ['HTTP_ORIGIN' => 'https://shop.example.com', 'HTTP_HOST' => 'shop.example.com:8443'],
            'host only string' => ['HTTP_ORIGIN' => 'shop.example.com'],
            'cross-site referer' => ['HTTP_REFERER' => 'https://evil.com/?https://shop.example.com/'],
            'referer path trick' => ['HTTP_REFERER' => 'https://evil.com/shop.example.com'],
            'array origin' => ['HTTP_ORIGIN' => ['https://shop.example.com']],
            'no source' => [],
            'no host header' => ['HTTP_ORIGIN' => 'https://shop.example.com', 'HTTP_HOST' => null],
        ];

        foreach ($cases as $label => $server) {
            $this->request($server);
            $this->assertFalse($this->uploader()->verify(), $label);
        }
    }

    public function testUploadRejectsWrongTokenFromCrossSite() {
        $this->request(['HTTP_MATRIX_TOKEN' => 'a', 'HTTP_ORIGIN' => 'https://evil.com'], ['matrix-token' => 'b']);

        $this->assertFalse($this->uploader()->verify());
    }

    public function testMemberSwitchOnlyAvailableForPost() {
        foreach (['POST' => true, 'GET' => false, 'HEAD' => false, 'PUT' => false] as $method => $expected) {
            $controller = (require APP_HOME . 'controller/backend/member/switch.php')
                ->method($method)
                ->name('/backend/member/switch')
                ->path('/backend/member/switch/123');

            $this->assertSame($expected, (bool) $controller->available(), $method);
        }
    }

    public function testMemberSwitchRequiresSingleId() {
        $controller = (require APP_HOME . 'controller/backend/member/switch.php')->method('POST')->name('/backend/member/switch');

        $this->assertSame(0, $controller->path('/backend/member/switch')->available());
        $this->assertSame(0, $controller->path('/backend/member/switch/1/2')->available());
    }

    public function testMemberSwitchPostStillNeedsCsrfToken() {
        $this->request([], ['matrix-token' => 'x']);
        $controller = (require APP_HOME . 'controller/backend/member/switch.php')->method('POST');

        $this->assertFalse($controller->verify());
    }

    public function testRoutingNeverDispatchesGetToMemberSwitch() {
        $this->request(['HTTP_MATRIX_TOKEN' => 't'], ['matrix-token' => 't']);

        $get = routing('/backend/member/switch/123', 'GET');
        $post = routing('/backend/member/switch/123', 'POST');

        $this->assertNotSame('/backend/member/switch', $get ? $get->name() : null);
        $this->assertSame('/backend/member/switch', $post->name());
        $this->assertSame(['123'], $post->args());

        $this->request([], ['matrix-token' => 't']);
        $this->assertNull(routing('/backend/member/switch/123', 'POST'));
    }

    public function testVendorSwitchMatchesMemberSwitch() {
        $controller = (require APP_HOME . 'controller/backend/vendor/switch.php')->name('/backend/vendor/switch')->path('/backend/vendor/switch/9');

        $this->assertSame(1, $controller->method('POST')->available());
        $this->assertFalse($controller->method('GET')->available());
    }

}
