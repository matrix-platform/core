<?php

namespace Tests\Unit;

use matrix\web\member\LoginForm as MemberLoginForm;
use matrix\web\vendor\LoginForm as VendorLoginForm;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

trait RedirectFakeSession {

    public $session = [];

    protected function get($name) {
        return $this->session[$name] ?? null;
    }

    protected function set($name, $value) {
        $this->session[$name] = $value;
    }

    protected function remove($name) {
        unset($this->session[$name]);
    }

}

class RedirectMemberLoginForm extends MemberLoginForm {

    use RedirectFakeSession;

    public $loggedIn = false;

    public function member() {
        return $this->loggedIn ? ['id' => 1] : false;
    }

    public function run() {
        return $this->process([]);
    }

}

class RedirectVendorLoginForm extends VendorLoginForm {

    use RedirectFakeSession;

    public $loggedIn = false;

    public function vendor() {
        return $this->loggedIn ? ['id' => 1] : false;
    }

    public function run() {
        return $this->process([]);
    }

}

class RedirectTest extends TestCase {

    private const FALLBACK = 'FALLBACK';

    private function allowedPaths() {
        return [
            'root' => ['/'],
            'backend page' => ['/backend/page/'],
            'query string' => ['/tw/member/orders?id=3&x=%2F%2F'],
            'fragment' => ['/a/b#frag'],
            'encoded slashes' => ['/%2F%2Fevil.com'],
            'encoded backslash' => ['/%5Cevil.com'],
            'utf8 path' => ['/會員/訂單'],
            'colon later in path' => ['/redirect?to=https://example.com'],
        ];
    }

    private function rejectedPaths() {
        return [
            'absolute https' => ['https://evil.com'],
            'absolute http uppercase' => ['HTTP://evil.com/'],
            'protocol relative' => ['//evil.com'],
            'triple slash' => ['///evil.com'],
            'slash backslash' => ['/\\evil.com'],
            'double backslash' => ['\\\\evil.com'],
            'backslash inside path' => ['/a\\b'],
            'tab between slashes' => ["/\t/evil.com"],
            'newline between slashes' => ["/\n/evil.com"],
            'trailing newline' => ["/member\n"],
            'carriage return between slashes' => ["/\r/evil.com"],
            'leading tab' => ["\t//evil.com"],
            'leading space' => [' /x'],
            'space inside' => ['/a b'],
            'nul byte' => ["/\0x"],
            'del char' => ["/x\x7f"],
            'javascript' => ['javascript:alert(1)'],
            'javascript mixed case' => ['JaVaScRiPt:alert(1)'],
            'javascript leading space' => [' javascript:alert(1)'],
            'data uri' => ['data:text/html,<script>alert(1)</script>'],
            'bare host' => ['evil.com'],
            'relative path' => ['member/'],
            'empty' => [''],
            'null' => [null],
            'array' => [['/x']],
            'integer' => [1],
            'false' => [false],
        ];
    }

    public function testSafePathKeepsSameSitePath() {
        foreach ($this->allowedPaths() as $label => list($path)) {
            $this->assertSame($path, safe_path($path, self::FALLBACK), $label);
        }
    }

    public function testSafePathRejectsUnsafeInput() {
        foreach ($this->rejectedPaths() as $label => list($path)) {
            $this->assertSame(self::FALLBACK, safe_path($path, self::FALLBACK), $label);
        }
    }

    public function testMemberLoginFormKeepsSafeReturnPath() {
        $form = $this->memberForm('/tw/member/orders?id=3');
        $result = $form->run();

        $this->assertSame('/tw/member/orders?id=3', $result['path']);
        $this->assertSame('/tw/member/orders?id=3', $form->session['RETURN_PATH']);
        $this->assertArrayNotHasKey('view', $result);
    }

    public function testMemberLoginFormReplacesUnsafeReturnPath() {
        foreach (['//evil.com', 'https://evil.com/x', '/\\evil.com', 'javascript:alert(document.cookie)', "/\t/evil.com"] as $path) {
            $form = $this->memberForm($path);
            $result = $form->run();

            $this->assertSame(APP_ROOT, $result['path'], json_encode($path));
            $this->assertSame(APP_ROOT, $form->session['RETURN_PATH'], json_encode($path));
        }
    }

    public function testMemberLoginFormWithoutArgumentDoesNotTouchSession() {
        $form = (new RedirectMemberLoginForm())->args([]);
        $result = $form->run();

        $this->assertSame(APP_ROOT, $result['path']);
        $this->assertSame([], $form->session);
    }

    public function testMemberLoginFormWithGarbageArgumentFallsBack() {
        $form = (new RedirectMemberLoginForm())->args(['@@@']);

        $this->assertSame(APP_ROOT, $form->run()['path']);
    }

    public function testLoggedInMemberIsRedirectedOnlyToSafePath() {
        $form = $this->memberForm('//evil.com');
        $form->loggedIn = true;
        $result = $form->run();

        $this->assertSame('302.php', $result['view']);
        $this->assertSame(APP_ROOT, $result['path']);
        $this->assertArrayNotHasKey('RETURN_PATH', $form->session);
    }

    public function testVendorLoginForm() {
        $this->assertSame('/vendor/orders', $this->vendorForm('/vendor/orders')->run()['path']);

        foreach (['//evil.com', 'https://evil.com', 'javascript:alert(1)', '/\\evil.com'] as $path) {
            $form = $this->vendorForm($path);
            $form->loggedIn = true;
            $result = $form->run();

            $this->assertSame(APP_ROOT . 'vendor/', $result['path'], json_encode($path));
            $this->assertSame('302.php', $result['view']);
        }
    }

    public function testBackendLoginKeepsSafePath() {
        $this->assertSame('/backend/member/', $this->backendLogin(base64_urlencode('/backend/member/'))['path']);
    }

    public function testBackendLoginRejectsJavascriptAndExternalUrls() {
        foreach (['javascript:alert(document.domain)', 'JAVASCRIPT:alert(1)', '//evil.com', 'https://evil.com', "/\n/evil.com", 'data:text/html,x'] as $path) {
            $this->assertSame(APP_ROOT . 'backend/', $this->backendLogin(base64_urlencode($path))['path'], json_encode($path));
        }
    }

    public function testBackendLoginWithoutArgumentUsesDefault() {
        $this->assertSame(APP_ROOT . 'backend/', $this->backendLogin(null)['path']);
    }

    public function testLoginPagesOnlyAcceptSingleTokenArgumentOnGet() {
        $controller = (require APP_HOME . 'controller/backend/login.php')->name('/backend/login');

        $this->assertSame(1, $controller->method('GET')->path('/backend/login/' . base64_urlencode('//evil.com'))->available());
        $this->assertSame(1, $controller->method('GET')->path('/backend/login')->available());
        $this->assertSame(0, $controller->method('GET')->path('/backend/login/a/b')->available());
        $this->assertSame(0, $controller->method('GET')->path('/backend/login/a.b')->available());
        $this->assertFalse($controller->method('POST')->path('/backend/login')->available());
    }

    private function memberForm($path) {
        return (new RedirectMemberLoginForm())->args([base64_urlencode($path)]);
    }

    private function vendorForm($path) {
        return (new RedirectVendorLoginForm())->args([base64_urlencode($path)]);
    }

    private function backendLogin($arg) {
        $controller = require APP_HOME . 'controller/backend/login.php';
        $controller->args($arg === null ? [] : [$arg]);

        $method = new ReflectionMethod($controller, 'process');
        $method->setAccessible(true);

        return $method->invoke($controller, []);
    }

}
