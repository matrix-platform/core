<?php

namespace Tests\Unit;

use matrix\utility\Func;
use matrix\view\Native;
use matrix\view\Twig;
use PHPUnit\Framework\TestCase;

class FunctionsResourceTest extends TestCase {

    private static function write($path, $content) {
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0700, true);
        }

        file_put_contents($path, $content);
    }

    public function testBase64UrlEncodingIsUrlSafeAndReversible() {
        $data = "\xfb\xff\xfe\x00中文";

        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]*$/', base64_urlencode($data));
        $this->assertSame('-__-', base64_urlencode("\xfb\xff\xfe"));
        $this->assertSame($data, base64_urldecode(base64_urlencode($data)));
        $this->assertSame('', base64_urlencode(''));
    }

    public function testCfgReadsNestedNamesAndMissingKeys() {
        $this->assertSame('Y-m-d', cfg('system.date'));
        $this->assertNull(cfg('system.no-such-key'));
        $this->assertNull(cfg('no-such-bundle.key'));
    }

    public function testFindAndLoadResource() {
        $this->assertSame(APP_HOME . 'cfg/system.php', find_resource('cfg/system.php'));
        $this->assertFalse(find_resource('cfg/nothing.php'));
        $this->assertNull(load_resource('cfg/nothing.php'));
        $this->assertNull(load_resource(APP_DATA . 'nothing.php', false));

        $file = APP_DATA . 'resource/counter.php';
        self::write($file, '<?php return new \stdClass();');

        $cached = load_resource($file, false);

        $this->assertSame($cached, load_resource($file, false));
        $this->assertNotSame($cached, load_resource($file, false, false));
        $this->assertSame($cached, load_resource($file, false));
    }

    public function testIsolateRequireHidesCallerScope() {
        $file = APP_DATA . 'resource/scope.php';
        self::write($file, '<?php return [isset($this), isset($secret), array_keys(get_defined_vars())];');
        $secret = 'x';

        $this->assertSame([false, false, []], isolate_require($file));
    }

    public function testDataFilePaths() {
        self::write(APP_DATA . 'probe/data', '{"a":1}');

        $this->assertSame(APP_DATA . 'probe/data', get_data_file('probe/data'));
        $this->assertFalse(get_data_file('probe/none'));
        $this->assertSame(APP_DATA . 'probe/none', get_data_file('probe/none', false));
        $this->assertFalse(get_data_file('probe'));
        $this->assertSame(['a' => 1], load_data('probe/data'));
        $this->assertSame([], load_data('probe/none'));
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testDataOverrideIsMergedIntoDefaultsAndCanBeChangedAtRuntime() {
        self::write(APP_DATA . 'cfg/sms', json_encode(['safe-point' => 5, 'extra' => 'x']));

        $this->assertSame(5, load_cfg('sms')['safe-point']);
        $this->assertSame('mitake', load_cfg('sms')['method']);
        $this->assertSame('x', cfg('sms.extra'));

        set_cfg('sms.safe-point', 7);
        $this->assertSame(7, cfg('sms.safe-point'));

        set_cfg('sms.safe-point');
        $this->assertNull(cfg('sms.safe-point'));
        $this->assertArrayNotHasKey('safe-point', load_cfg('sms'));
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testI18nFallbacksAndRuntimeOverride() {
        $this->assertSame(load_i18n('options/gender'), load_i18n('options/gender', 'tw'));
        $this->assertSame('{unit.no-such-key}', i18n('unit.no-such-key'));
        $this->assertSame('預設', i18n('unit.no-such-key', '預設'));

        set_i18n('unit.no-such-key', '已設定');
        $this->assertSame('已設定', i18n('unit.no-such-key', '預設'));

        set_i18n('unit.no-such-key');
        $this->assertSame('{unit.no-such-key}', i18n('unit.no-such-key'));
    }

    public function testLoadOptionsSkipsNullTitles() {
        set_i18n('options/test-options.a', '甲');
        set_i18n('options/test-options.b', '');
        set_i18n('options/test-options.c', '丙');
        set_i18n('options/test-options.c');

        $this->assertSame(['a' => ['title' => '甲'], 'b' => ['title' => '']], load_options('test-options'));
    }

    public function testLoadFnReturnsCallableOrWrapper() {
        $this->assertSame('零', call_user_func(load_fn('chinese_number'), 0));
        $this->assertSame(load_fn('chinese_number'), call_user_func(load_fn('chinese_number', true)));
        $this->assertNull(load_fn('no_such_function'));
    }

    public function testFuncProxyCallsFunctionByName() {
        $this->assertSame('五', Func::chinese_number(5));
        $this->assertSame('六', Func::chinese_number(6));
    }

    public function testTableLoadsDefinitionByNameAndRejectsUnknown() {
        $this->assertSame('SmsLog', table('SmsLog')->name());
        $this->assertSame(table('SmsLog'), table('SmsLog'));
        $this->assertNotSame(table('SmsLog'), table('SmsLog', false));

        $this->expectExceptionMessage('Table `NoSuchTable` not found.');
        table('NoSuchTable');
    }

    public function testDbWithoutCredentialsIsNullAndCached() {
        defined('NODB_NAME') || define('NODB_NAME', '');
        defined('NODB_USER') || define('NODB_USER', 'nobody');
        defined('NODB_PASSWORD') || define('NODB_PASSWORD', null);

        $this->assertNull(db('NODB'));
        $this->assertNull(db('NODB'));
    }

    public function testNowAndTodayUseConfiguredFormatAndStayStable() {
        $now = now();
        $today = today();

        $this->assertSame($now, date('Y-m-d H:i:s', strtotime($now)));
        $this->assertSame($today, date('Y-m-d', strtotime($today)));
        $this->assertSame($now, now());
        $this->assertSame($today, today());
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testNowAndTodayHonourCustomFormats() {
        set_cfg('system.timestamp', 'YmdHis');
        set_cfg('system.date', 'd/m/Y');

        $this->assertMatchesRegularExpression('/^\d{14}$/', now());
        $this->assertMatchesRegularExpression('#^\d{2}/\d{2}/\d{4}$#', today());
    }

    public function testLoggingWritesToNamedFileWithCliPrefix() {
        $logger = logging('unit-probe');
        $logger->error('探針訊息', ['id' => 7]);

        $files = glob(APP_LOG . 'cli-unit-probe-*');

        $this->assertSame($logger, logging('unit-probe'));
        $this->assertCount(1, $files);
        $this->assertStringContainsString('unit-probe.ERROR: 探針訊息 {"id":7}', file_get_contents($files[0]));
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testGetUrlPrefersBaseUrl() {
        define('BASE_URL', 'https://base.example.test');
        $_SERVER['HTTP_HOST'] = 'other.example.test';

        $this->assertSame('https://base.example.test/a?b=1', get_url('/a?b=1'));
        $this->assertNull(get_image_url(null));
        $this->assertNull(get_image_url(''));
        $this->assertSame('https://base.example.test/images/320/0/' . base64_urlencode('2026/a.png'), get_image_url('2026/a.png', 320));
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testGetUrlBuildsFromRequestHost() {
        $_SERVER['HTTP_HOST'] = 'shop.example.test:8080';

        $this->assertSame('http://shop.example.test:8080/x', get_url('/x'));

        define('HTTPS', true);

        $this->assertSame('https://shop.example.test:8080/x', get_url('/x'));
    }

    public function webpRequests() {
        return [
            [['HTTP_ACCEPT' => 'text/html,image/webp,*/*', 'HTTP_USER_AGENT' => 'x'], true],
            [['HTTP_ACCEPT' => '*/*', 'HTTP_USER_AGENT' => 'Mozilla/5.0 Chrome/120.0'], true],
            [['HTTP_ACCEPT' => 'image/png', 'HTTP_USER_AGENT' => 'Mozilla/5.0 Firefox/60'], false],
            [['HTTP_ACCEPT' => null, 'HTTP_USER_AGENT' => null], false],
        ];
    }

    /**
     * @dataProvider webpRequests
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testWebpSupportDetection($server, $expected) {
        $_SERVER = array_replace($_SERVER, $server);

        $this->assertSame($expected, webp());
    }

    public function testLookupChoosesViewEngineByExtension() {
        $this->assertInstanceOf(Twig::class, lookup('backend/x.twig'));
        $this->assertInstanceOf(Native::class, lookup('raw.php'));
        $this->assertInstanceOf(Native::class, lookup('noextension'));
    }

    public function testNativeViewRendersResourceWithControllerAndResult() {
        $response = new class() {
            public $data;

            public function json($data) {
                $this->data = $data;
            }
        };
        $controller = new class($response) {
            private $response;

            public function __construct($response) {
                $this->response = $response;
            }

            public function response() {
                return $this->response;
            }
        };

        lookup('raw.php')->render($controller, [], ['success' => true]);

        $this->assertSame(['success' => true], $response->data);
    }

    public function testMissingViewsAreReported() {
        try {
            (new Native('nothing.php'))->render(null, [], []);
            $this->fail('expected exception');
        } catch (\Exception $e) {
            $this->assertSame('View `nothing.php` not found.', $e->getMessage());
        }

        $this->expectException(\Twig\Error\LoaderError::class);
        (new Twig('nothing.twig'))->render(null, [], []);
    }

    public function testRoutingReturnsNullForUnknownPathOrWrongMethod() {
        $this->assertNull(routing('/no/such/page', 'GET'));
        $this->assertNull(routing('/', 'GET'));
    }

    public function testResourceFoldersAndRoutingWithAnApplicationLayer() {
        $result = self::layered();

        $this->assertSame('app', $result['find']);
        $this->assertSame([
            'title' => 'app',
            'nested' => ['keep' => 'core', 'replace' => 'app'],
            'core-only' => 1,
        ], $result['union']);
        $this->assertNull($result['union-none']);
        $this->assertSame('app', $result['app-date']);
        $this->assertSame([true, true, false, false], $result['table-flags']);
        $this->assertSame(['/shop', [], '/shop'], $result['routes']['/shop']);
        $this->assertSame(['/shop/', ['9', 'x'], '/shop/9/x'], $result['routes']['/shop/9/x']);
        $this->assertSame(['/shop/item', ['5'], '/shop/item/5'], $result['routes']['/shop/item/5']);
        $this->assertSame(['/shop/', ['7', 'edit'], '/shop/7/edit'], $result['routes']['content']);
        $this->assertNull($result['routes']['/locked']);
        $this->assertNull($result['routes']['/shop|POST']);
    }

    private static function layered() {
        $dir = APP_DATA . 'layered-' . bin2hex(random_bytes(4)) . '/';
        $app = $dir . 'app/';
        $core = $dir . 'core/';

        self::write($app . 'cfg/sample.php', '<?php return ["title" => "app", "nested" => ["replace" => "app"]];');
        self::write($core . 'cfg/sample.php', '<?php return ["title" => "core", "nested" => ["keep" => "core", "replace" => "core"], "core-only" => 1];');
        self::write($app . 'cfg/system.php', '<?php return ["date" => "app"];');
        self::write($app . 'cfg/backend.php', '<?php return ["cloneable-table" => "One", "exportable-table" => "One|Two"];');
        self::write($app . 'marker', 'app');
        self::write($core . 'marker', 'core');

        $table = '<?php return new class() {
            private $flags = ["cloneable" => false, "exportable" => false];
            public function cloneable($v = null) { if ($v === null) { return $this->flags["cloneable"]; } $this->flags["cloneable"] = $v; return $this; }
            public function exportable($v = null) { if ($v === null) { return $this->flags["exportable"]; } $this->flags["exportable"] = $v; return $this; }
            public function name($n) { return $this; }
        };';
        self::write($app . 'table/One.php', $table);
        self::write($app . 'table/Three.php', $table);

        $any = '<?php return new class() extends matrix\web\Controller {
            public function available() { return $this->method() === "GET"; }
            public function verify() { return %s; }
            public function info() { return [$this->name(), $this->args(), $this->path()]; }
        };';

        foreach (['shop', 'shop/item', 'shop/content'] as $name) {
            self::write($app . "controller/{$name}.php", sprintf($any, 'true'));
        }

        self::write($app . 'controller/locked.php', sprintf($any, 'false'));

        $vendor = getenv('MATRIX_VENDOR');

        self::write($dir . 'run.php', sprintf('<?php
define("APP_HOME", %s); define("APP_DATA", %s); define("RESOURCE_FOLDERS", ["app" => %s, "core" => %s]); define("LANGUAGE", "tw");
require %s; require APP_HOME . "include/functions.php";
spl_autoload_register(function ($name) { $file = APP_HOME . "class/" . str_replace("\\\\", "/", $name) . ".php"; if (is_file($file)) { require $file; } });
$routes = [];
foreach (["/shop", "/shop/9/x", "/shop/item/5", "content" => "/shop/7/edit", "/locked", "/shop|POST"] as $key => $path) {
    $key = is_string($key) ? $key : $path;
    list($path, $method) = array_pad(explode("|", $path), 2, "GET");
    $controller = routing($path, $method);
    $routes[$key] = $controller ? $controller->info() : null;
}
$one = table("One"); $three = table("Three");
echo json_encode([
    "find" => file_get_contents(find_resource("marker")),
    "union" => union_resource("cfg/sample.php"),
    "union-none" => union_resource("cfg/none.php"),
    "app-date" => cfg("system.date"),
    "table-flags" => [$one->cloneable(), $one->exportable(), $three->cloneable(), $three->exportable()],
    "routes" => $routes,
]);
', var_export(APP_HOME, true), var_export($dir . 'data/', true), var_export($app, true), var_export($core, true), var_export("{$vendor}/autoload.php", true)));

        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($dir . 'run.php') . ' 2>&1', $output, $status);
        exec('rm -rf ' . escapeshellarg($dir));

        $result = json_decode(implode("\n", $output), true);

        if ($status !== 0 || !is_array($result)) {
            self::fail("subprocess failed ({$status}): " . implode("\n", $output));
        }

        return $result;
    }

}
