<?php

namespace Tests\Unit;

use matrix\web\backend\bundle\GetBundle;
use matrix\web\backend\bundle\ListBundle;
use matrix\web\backend\bundle\UpdateBundle;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

class BundleNullCfgResponse {

    public $json;

    public function json($data) {
        $this->json = $data;
    }

}

class BundleNullCfgController {

    private $response;

    public function __construct() {
        $this->response = new BundleNullCfgResponse();
    }

    public function menus() {
        return ['i18n/base' => ['parent' => null, 'ranking' => 100]];
    }

    public function node() {
        return 'i18n/base';
    }

    public function permitted($node) {
        return false;
    }

    public function response() {
        return $this->response;
    }

}

class BundleNullCfgTest extends TestCase {

    private $deprecations = [];

    protected function setUp(): void {
        defined('USER_ID') || define('USER_ID', 2);

        set_error_handler(function ($level, $message, $file, $line) {
            $this->deprecations[] = "{$message} at {$file}:{$line}";

            return true;
        }, E_DEPRECATED | E_USER_DEPRECATED);
    }

    protected function tearDown(): void {
        restore_error_handler();
    }

    private static function process($controller, $form = []) {
        $method = new ReflectionMethod($controller, 'process');
        $method->setAccessible(true);

        return $method->invoke($controller, $form);
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testNonRootBundleControllersWithoutAllowListRaiseNoDeprecation() {
        $this->assertNull(cfg('backend.i18n/base'));

        $list = self::process((new ListBundle())->node('i18n/base'));
        $get = self::process((new GetBundle())->node('i18n/base/')->args(['base', 'backend'])->menu(['parent' => 'i18n/base']));
        $update = self::process((new UpdateBundle())->node('i18n/base/update')->file('backend'));

        $this->assertSame([], $list['data']);
        $this->assertSame('error.data-not-found', $get['error']);
        $this->assertSame('error.data-not-found', $update['error']);
        $this->assertSame([], $this->deprecations);
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testBundleFormViewWithoutTabbedBundleRaisesNoDeprecation() {
        $this->assertNull(cfg('backend.tabbed-bundle'));

        set_cfg('backend.form', 'raw.php');

        $controller = new BundleNullCfgController();
        $form = [];
        $result = [
            'success' => true,
            'data' => ['title' => 'T'],
            'default' => ['title' => 'T'],
            'file' => 'backend',
            'path' => 'i18n/base',
            'prefix' => 'i18n/base.backend',
        ];

        ob_start();
        require APP_HOME . 'view/native/backend/bundle/form.php';
        ob_end_clean();

        $this->assertSame([], $this->deprecations);
    }

}
