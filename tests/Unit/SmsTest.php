<?php

namespace Tests\Unit;

use matrix\utility\Func;
use PHPUnit\Framework\TestCase;
use Twig\Sandbox\SecurityError;

class SmsFakeStream {

    public static $requests = [];
    public static $response = '';

    public $context;

    private $sent = false;

    public function stream_open($path, $mode, $options, &$opened) {
        self::$requests[] = ['url' => $path, 'http' => stream_context_get_options($this->context)['http'] ?? []];

        return true;
    }

    public function stream_read($count) {
        if ($this->sent) {
            return '';
        }

        $this->sent = true;

        return self::$response;
    }

    public function stream_eof() {
        return $this->sent;
    }

    public function stream_stat() {
        return [];
    }

}

class SmsTest extends TestCase {

    private $server;
    private $warnings = [];

    protected function setUp(): void {
        SmsFakeStream::$requests = [];
        SmsFakeStream::$response = '';
        stream_wrapper_register('fakesms', SmsFakeStream::class);
    }

    protected function tearDown(): void {
        stream_wrapper_unregister('fakesms');

        if ($this->server) {
            fclose($this->server);
            $this->server = null;
        }
    }

    private static function options($overrides) {
        return array_replace(load_cfg('sms'), ['mobile' => '0912345678', 'text' => '驗證碼 123&x=1'], $overrides);
    }

    private function send($overrides, $response = '') {
        SmsFakeStream::$response = $response;

        return Func::send_sms(self::options($overrides));
    }

    private function quietly($callback) {
        set_error_handler(function ($severity, $message) {
            $this->warnings[] = $message;

            return true;
        });

        try {
            return $callback();
        } finally {
            restore_error_handler();
        }
    }

    public function testDefaultConfigTimeoutIsTen() {
        $this->assertSame(10, load_cfg('sms')['timeout']);
    }

    public function testTimeoutComesFromConfig() {
        $cases = [[2, 2], [0.5, 0.5], [0, 10], [null, 10], ['', 10], ['3', '3']];

        foreach ($cases as list($timeout, $expected)) {
            SmsFakeStream::$requests = [];
            $this->send(['method' => 'mitake', 'key' => 'k', 'url' => 'fakesms://mitake/?{{ mobile }}', 'timeout' => $timeout], 'statuscode=9');

            $this->assertCount(1, SmsFakeStream::$requests);
            $this->assertSame($expected, SmsFakeStream::$requests[0]['http']['timeout'], var_export($timeout, true));
        }
    }

    public function testMissingTimeoutKeyDefaultsToTen() {
        $options = self::options(['method' => 'as1010', 'key' => 'k', 'url' => 'fakesms://as1010/']);
        unset($options['timeout']);

        $this->assertFalse(Func::send_sms($options));
        $this->assertSame(10, SmsFakeStream::$requests[0]['http']['timeout']);
    }

    public function testEveryProviderUsesTimeout() {
        $cases = [
            'as1010' => '0',
            'every8d' => '-1',
            'mitake' => 'statuscode=9',
            'sms1111' => 'not json',
            'smsget' => '{"stats":false}',
        ];

        foreach ($cases as $method => $response) {
            SmsFakeStream::$requests = [];

            $this->assertFalse($this->send(['method' => $method, 'key' => 'k', 'url' => "fakesms://{$method}/", 'timeout' => 4], $response), $method);
            $this->assertCount(1, SmsFakeStream::$requests, $method);
            $this->assertSame(4, SmsFakeStream::$requests[0]['http']['timeout'], $method);
        }
    }

    public function testGetProvidersRenderUrlWithEncodedText() {
        $this->send(['method' => 'mitake', 'key' => 'u&1', 'screct' => 'p', 'prefix' => '886', 'url' => 'fakesms://mitake/?u={{ key|url_encode }}&p={{ screct }}&d={{ mobile }}&b={{ text|url_encode }}', 'timeout' => 4], 'statuscode=9');

        $request = SmsFakeStream::$requests[0];

        $this->assertSame('fakesms://mitake/?u=u%261&p=p&d=886912345678&b=%E9%A9%97%E8%AD%89%E7%A2%BC%20123%26x%3D1', $request['url']);
        $this->assertArrayNotHasKey('method', $request['http']);
        $this->assertArrayNotHasKey('content', $request['http']);
    }

    public function testUrlTemplateIsSandboxed() {
        $this->expectException(SecurityError::class);

        $this->send(['method' => 'mitake', 'key' => 'k', 'url' => 'fakesms://x/?{{ constant("PHP_VERSION") }}']);
    }

    public function testEvery8dStillPostsForm() {
        $this->assertFalse($this->send(['method' => 'every8d', 'key' => 'uid', 'screct' => 'pw&d', 'url' => 'fakesms://every8d/send', 'timeout' => 3], '-1,error'));

        $request = SmsFakeStream::$requests[0];
        parse_str($request['http']['content'], $form);

        $this->assertSame('fakesms://every8d/send', $request['url']);
        $this->assertSame('POST', $request['http']['method']);
        $this->assertSame('Content-Type: application/x-www-form-urlencoded; charset=utf-8', $request['http']['header']);
        $this->assertSame(3, $request['http']['timeout']);
        $this->assertSame(['UID' => 'uid', 'PWD' => 'pw&d', 'SB' => '', 'MSG' => '驗證碼 123&x=1', 'DEST' => '0912345678', 'ST' => ''], $form);
    }

    public function testHangingProviderTimesOut() {
        $this->server = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        $this->assertNotFalse($this->server, $error);
        $address = stream_socket_get_name($this->server, false);

        $start = microtime(true);
        $result = $this->quietly(function () use ($address) {
            return Func::send_sms(self::options(['method' => 'mitake', 'key' => 'k', 'url' => "http://{$address}/?d={{ mobile }}", 'timeout' => 1]));
        });
        $elapsed = microtime(true) - $start;

        $this->assertFalse($result);
        $this->assertGreaterThanOrEqual(0.9, $elapsed);
        $this->assertLessThan(3, $elapsed);
        $this->assertNotEmpty($this->warnings);
    }

    public function testSuccessfulResponsesLogAndNotifyWithParsedPoints() {
        $results = self::isolated();

        $this->assertTrue($results['smsget-low']['result']);
        $this->assertSame([['SmsLog', '0912345678'], ['MailLog', '當前點數 7 低於安全值 30，請儘速充值。']], $results['smsget-low']['inserts']);

        $this->assertTrue($results['smsget-ok']['result']);
        $this->assertSame([['SmsLog', '0912345678']], $results['smsget-ok']['inserts']);

        $this->assertTrue($results['every8d-low']['result']);
        $this->assertSame([['SmsLog', '0912345678'], ['MailLog', '當前點數 5 低於安全值 30，請儘速充值。']], $results['every8d-low']['inserts']);
        $this->assertSame('POST', $results['every8d-low']['method']);

        $this->assertTrue($results['mitake-low']['result']);
        $this->assertSame([['SmsLog', '0912345678'], ['MailLog', '當前點數 12 低於安全值 30，請儘速充值。']], $results['mitake-low']['inserts']);

        $this->assertTrue($results['smsget-test-key']['result']);
        $this->assertSame([['SmsLog', '0912345678']], $results['smsget-test-key']['inserts']);
        $this->assertSame(0, $results['smsget-test-key']['requests']);
    }

    private static function isolated() {
        $dir = APP_DATA . 'sms-' . bin2hex(random_bytes(4)) . '/';
        mkdir($dir . 'res/table', 0700, true);
        $vendor = getenv('MATRIX_VENDOR') ?: APP_HOME . 'vendor';

        $table = '<?php
return new class() {
    private $name;
    public function __call($method, $args) { return $this; }
    public function name($name) { $this->name = $name; return $this; }
    public function model() {
        $name = $this->name;
        return new class($name) {
            private $name;
            public function __construct($name) { $this->name = $name; }
            public function insert($data) { $GLOBALS["inserts"][] = [$this->name, $this->name === "SmsLog" ? $data["receiver"] : $data["content"]]; return $data; }
        };
    }
};
';
        file_put_contents($dir . 'res/table/SmsLog.php', $table);
        file_put_contents($dir . 'res/table/MailLog.php', $table);

        file_put_contents($dir . 'sms.php', sprintf('<?php
define("APP_HOME", %s); define("APP_DATA", %s); define("APP_LOG", APP_DATA . "log/"); define("APP_ROOT", "/"); define("APP_PATH", "/");
define("RESOURCE_FOLDERS", ["test" => %s, "core" => APP_HOME]); define("LANGUAGE", "tw"); define("LANGUAGES", ["tw"]); define("MULTILINGUAL", false);
require %s; require APP_HOME . "include/functions.php";
spl_autoload_register(function ($name) { $file = find_resource("class/" . str_replace("\\\\", "/", $name) . ".php"); if ($file !== false) { isolate_require($file); } }, true, true);
class FakeStream {
    public static $requests = [];
    public static $response = "";
    public $context;
    private $sent = false;
    public function stream_open($path, $mode, $options, &$opened) { self::$requests[] = stream_context_get_options($this->context)["http"] ?? []; return true; }
    public function stream_read($count) { if ($this->sent) { return ""; } $this->sent = true; return self::$response; }
    public function stream_eof() { return $this->sent; }
    public function stream_stat() { return []; }
}
stream_wrapper_register("fakesms", "FakeStream");
set_i18n("template/sms-warning.to", "ops@example.com");
$cases = [
    "smsget-low" => [["method" => "smsget", "key" => "k"], json_encode(["stats" => true, "error_code" => "000", "error_msg" => "0|1|7"])],
    "smsget-ok" => [["method" => "smsget", "key" => "k"], json_encode(["stats" => true, "error_code" => "000", "error_msg" => "0|1|500"])],
    "every8d-low" => [["method" => "every8d", "key" => "k"], "5,1,1,0,id"],
    "mitake-low" => [["method" => "mitake", "key" => "k"], "[1]\nmsgid=1\nstatuscode=1\nAccountPoint=12\n"],
    "smsget-test-key" => [["method" => "smsget", "key" => "00000"], ""],
];
$out = [];
foreach ($cases as $label => list($options, $response)) {
    $GLOBALS["inserts"] = [];
    FakeStream::$requests = [];
    FakeStream::$response = $response;
    $result = matrix\utility\Func::send_sms(array_replace(load_cfg("sms"), ["url" => "fakesms://sms/?{{ mobile }}", "mobile" => "0912345678", "text" => "t", "safe-point" => 30], $options));
    $out[$label] = ["result" => $result, "inserts" => $GLOBALS["inserts"], "requests" => count(FakeStream::$requests), "method" => FakeStream::$requests[0]["method"] ?? null];
}
echo json_encode($out);
', var_export(APP_HOME, true), var_export($dir . 'data/', true), var_export($dir . 'res/', true), var_export("{$vendor}/autoload.php", true)));

        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($dir . 'sms.php') . ' 2>&1', $output, $status);
        exec('rm -rf ' . escapeshellarg($dir));

        $result = json_decode(implode("\n", $output), true);

        if ($status !== 0 || !is_array($result)) {
            self::fail("subprocess failed ({$status}): " . implode("\n", $output));
        }

        return $result;
    }

}
