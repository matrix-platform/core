<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use ReflectionMethod;

class ExternalNavigationTest extends TestCase {

    private $server;

    protected function setUp(): void {
        $this->server = $_SERVER;
        $_SERVER['HTTP_HOST'] = 'shop.example.com';
        unset($_SERVER['HTTP_SEC_FETCH_SITE'], $_SERVER['HTTP_REFERER']);
    }

    protected function tearDown(): void {
        $_SERVER = $this->server;
    }

    private static function headers($site, $referer = null) {
        unset($_SERVER['HTTP_SEC_FETCH_SITE'], $_SERVER['HTTP_REFERER']);

        if ($site !== null) {
            $_SERVER['HTTP_SEC_FETCH_SITE'] = $site;
        }

        if ($referer !== null) {
            $_SERVER['HTTP_REFERER'] = $referer;
        }
    }

    public function testSecFetchSiteDecides() {
        $cases = [
            ['cross-site', null, true],
            ['same-site', null, true],
            ['same-origin', null, false],
            ['none', null, false],
            ['Same-Origin', null, false],
            ['cross-site', 'https://shop.example.com/x', true],
            ['same-origin', 'https://evil.test/', false],
        ];

        foreach ($cases as [$site, $referer, $expected]) {
            self::headers($site, $referer);

            $this->assertSame($expected, is_external_navigation(), json_encode([$site, $referer]));
        }
    }

    public function testRefererIsUsedWithoutSecFetchSite() {
        $cases = [
            [null, false],
            ['', false],
            ['https://shop.example.com/backend/', false],
            ['http://SHOP.example.com/page', false],
            ['https://evil.test/', true],
            ['https://shop.example.com.evil.test/', true],
            ['https://shop.example.com:8443/', true],
            ['about:blank', true],
        ];

        foreach ($cases as [$referer, $expected]) {
            self::headers(null, $referer);

            $this->assertSame($expected, is_external_navigation(), json_encode($referer));
        }

        self::headers('', 'https://evil.test/');
        $this->assertTrue(is_external_navigation());
    }

    private static function backendLogin($arg) {
        $controller = require APP_HOME . 'controller/backend/login.php';
        $controller->args([$arg]);

        $method = new ReflectionMethod($controller, 'process');
        $method->setAccessible(true);

        return $method->invoke($controller, [])['path'];
    }

    public function testBackendLoginIgnoresReturnPathFromExternalNavigation() {
        $arg = base64_urlencode('/backend/member/switch/5');

        self::headers('cross-site');
        $this->assertSame(APP_ROOT . 'backend/', self::backendLogin($arg));

        self::headers(null, 'https://evil.test/');
        $this->assertSame(APP_ROOT . 'backend/', self::backendLogin($arg));

        self::headers('same-origin');
        $this->assertSame('/backend/member/switch/5', self::backendLogin($arg));

        self::headers(null);
        $this->assertSame('/backend/member/switch/5', self::backendLogin($arg));
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testBackendShellDropsDeepPathFromExternalNavigation() {
        $results = [];

        foreach ([['cross-site', ['member', 'switch', '5']], ['same-site', ['mail-log', 'resend', '9']]] as [$site, $args]) {
            self::headers($site);
            $controller = (require APP_HOME . 'controller/backend.php')->name('/backend')->method('GET')->args($args);
            $controller->execute();
            $results[] = $controller->response()->redirect();
        }

        $this->assertSame([APP_ROOT . 'backend/', APP_ROOT . 'backend/'], $results);
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testBackendShellKeepsDeepPathFromSameOriginOrTypedUrl() {
        foreach (['same-origin', 'none', null] as $site) {
            self::headers($site);
            $_SERVER['REQUEST_URI'] = '/backend/group';
            $controller = (require APP_HOME . 'controller/backend.php')->name('/backend')->method('GET')->args(['group']);
            @$controller->execute();

            $this->assertSame(APP_ROOT . 'backend/login/' . base64_urlencode('/backend/group'), $controller->response()->redirect(), json_encode($site));
        }
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testBackendShellWithoutDeepPathIsUnaffected() {
        self::headers('cross-site');
        $_SERVER['REQUEST_URI'] = '/backend/';
        $controller = (require APP_HOME . 'controller/backend.php')->name('/backend')->method('GET')->args([]);
        @$controller->execute();

        $this->assertSame(APP_ROOT . 'backend/login/' . base64_urlencode('/backend/'), $controller->response()->redirect());
    }

}
