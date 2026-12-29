<?php

namespace Tests\Feature;

use matrix\web\Controller;
use matrix\web\Validator;
use Tests\Support\DatabaseTestCase;

/**
 * 請求解析（GET/POST/JSON/上傳欄位/加密表單）。400 路徑會 exit，改在子行程執行。
 */
class RequestWrapTest extends DatabaseTestCase {

    protected function setUp(): void {
        parent::setUp();

        $this->reset();
    }

    protected function tearDown(): void {
        $this->reset();
    }

    private function reset() {
        $_GET = [];
        $_POST = [];
        $_FILES = [];
        unset($_SERVER['CONTENT_TYPE']);
    }

    private function wrap($method, $controller = null) {
        $controller = $controller ?: new RequestWrapController();
        $controller->method($method);

        return $controller->form();
    }

    private function privateKey() {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($key, $private);
        file_put_contents(APP_DATA . 'rsa-private-key', $private);

        return openssl_pkey_get_details($key)['key'];
    }

    private function envelope($public, $aesKey, array $payload) {
        openssl_public_encrypt(json_encode(['key' => base64_encode($aesKey)]), $encrypted, $public, OPENSSL_PKCS1_OAEP_PADDING);

        return [
            'KEY' => base64_urlencode($encrypted),
            'DATA' => base64_urlencode(aes_encrypt(json_encode($payload, JSON_UNESCAPED_UNICODE), $aesKey)),
        ];
    }

    private function statusInChildProcess($setup) {
        $script = APP_DATA . 'wrap-' . bin2hex(random_bytes(4)) . '.php';

        file_put_contents($script, '<?php require ' . var_export(APP_HOME . 'tests/bootstrap.php', true) . ';'
            . 'register_shutdown_function(function () { echo "status=", var_export(http_response_code(), true); });'
            . '$_GET = []; $_POST = []; $_FILES = [];'
            . $setup
            . '$c = new class() extends matrix\web\Controller {'
            . '    protected function get($n) { return null; }'
            . '    protected function set($n, $v) {}'
            . '    public function form() { return $this->wrap(); }'
            . '};'
            . '$c->method("POST"); $c->form(); echo "accepted;";');

        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script) . ' 2>&1', $lines);

        return implode("\n", $lines);
    }

    public function testGetUsesQueryOnly() {
        $_GET = ['a' => '1'];
        $_POST = ['b' => '2'];

        $this->assertSame(['a' => '1'], $this->wrap('GET'));
    }

    public function testPostFieldsOverrideQuery() {
        $_GET = ['a' => 'query', 'b' => 'query'];
        $_POST = ['a' => 'body'];

        $this->assertSame(['a' => 'body', 'b' => 'query'], $this->wrap('POST'));
    }

    public function testOtherMethodsYieldEmptyForm() {
        $_GET = ['a' => '1'];

        $this->assertSame([], $this->wrap('OPTIONS'));
        $this->assertSame([], $this->wrap('DELETE'));
    }

    public function testJsonFieldReplacesPostFields() {
        $_POST = ['JSON' => "{\"name\":\"\u{4E2D}\",\"n\":3,\"list\":[1,2]}", 'ignored' => 'x'];

        $this->assertSame(['name' => '中', 'n' => 3, 'list' => [1, 2]], $this->wrap('POST'));
    }

    public function testBmpUnicodeEscapesAreDecoded() {
        $_POST = ['JSON' => '{"name":"\u4e2d\u6587"}'];

        $this->assertSame(['name' => '中文'], $this->wrap('POST'));
    }

    public function testRawControlCharactersInJsonAreTolerated() {
        $_POST = ['JSON' => "{\"a\":\"line1\nline2\",\n\t\"b\":1}"];

        $this->assertSame(['a' => 'line1line2', 'b' => 1], $this->wrap('POST'));
    }

    public function testEscapedQuoteWrittenAsUnicodeEscapeIsAccepted() {
        $_POST = ['JSON' => '{"a":"say \u0022hi\u0022"}'];

        $this->assertSame(['a' => 'say "hi"'], $this->wrap('POST'));
    }

    public function testSurrogatePairEscapesAreAccepted() {
        $_POST = ['JSON' => '{"a":"\ud83d\ude00"}'];

        $this->assertSame(['a' => "\u{1F600}"], $this->wrap('POST'));
    }

    public function testScalarJsonFieldIsRejectedAsBadRequest() {
        $output = $this->statusInChildProcess('$_POST = ["JSON" => "5"];');

        $this->assertStringContainsString('status=400', $output);
        $this->assertStringNotContainsString('TypeError', $output);
    }

    public function testInvalidJsonIsRejectedAsBadRequest() {
        $output = $this->statusInChildProcess('$_POST = ["JSON" => "{broken"];');

        $this->assertStringContainsString('status=400', $output);
        $this->assertStringNotContainsString('accepted;', $output);
    }

    public function testUploadedFilesAreListedAndFailedOnesDropped() {
        $_FILES = [
            'one' => ['name' => 'a.png', 'tmp_name' => '/tmp/a', 'error' => UPLOAD_ERR_OK],
            'none' => ['name' => '', 'tmp_name' => '', 'error' => UPLOAD_ERR_NO_FILE],
            'many' => [
                'name' => ['b.png', 'c.png', 'd.png'],
                'tmp_name' => ['/tmp/b', '', '/tmp/d'],
                'error' => [UPLOAD_ERR_OK, UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_OK],
            ],
        ];

        $this->assertSame([
            'one' => [['name' => 'a.png', 'path' => '/tmp/a']],
            'none' => [],
            'many' => [['name' => 'b.png', 'path' => '/tmp/b'], ['name' => 'd.png', 'path' => '/tmp/d']],
        ], $this->wrap('POST'));
    }

    public function testEncryptedFormIsDecryptedAndKeyRememberedForLaterRequests() {
        $public = $this->privateKey();
        $aesKey = random_bytes(32);
        $controller = new RequestWrapController();

        $_POST = $this->envelope($public, $aesKey, ['username' => '王小明']) + ['plain' => 'p'];

        $this->assertSame(['plain' => 'p', 'username' => '王小明'], $this->wrap('POST', $controller));

        $_POST = ['DATA' => base64_urlencode(aes_encrypt('{"again":1}', $aesKey))];

        $this->assertSame(['again' => 1], $this->wrap('POST', $controller));
    }

    public function testDecryptedNonObjectKeepsDataField() {
        $public = $this->privateKey();
        $aesKey = random_bytes(32);
        openssl_public_encrypt(json_encode(['key' => base64_encode($aesKey)]), $encrypted, $public, OPENSSL_PKCS1_OAEP_PADDING);
        $data = base64_urlencode(aes_encrypt('"text"', $aesKey));

        $_POST = ['KEY' => base64_urlencode($encrypted), 'DATA' => $data];

        $this->assertSame(['DATA' => $data], $this->wrap('POST'));
    }

    public function testBadEncryptionKeyIsRejected() {
        $this->privateKey();

        $output = $this->statusInChildProcess('$_POST = ["KEY" => "garbage", "DATA" => "garbage"];');

        $this->assertStringContainsString('status=400', $output);
        $this->assertStringNotContainsString('accepted;', $output);
    }

    public function testEncryptedDataWithoutNegotiatedKeyIsRejected() {
        $output = $this->statusInChildProcess('$_POST = ["DATA" => "AAAA"];');

        $this->assertStringContainsString('status=400', $output);
    }

    public function testWebValidatorReportsRequiredAndFailedType() {
        $form = new RequestWrapValidated(['rules' => ['mail' => 'email', 'name' => 'string', 'ok' => 'integer']]);

        $this->assertSame([
            ['name' => 'mail', 'type' => 'email'],
            ['name' => 'name', 'type' => 'required'],
        ], $form->check(['mail' => 'x', 'ok' => '5']));
    }

    public function testWebValidatorWithoutRulesAcceptsAnything() {
        $this->assertSame([], (new RequestWrapValidated([]))->check(['anything' => 'x']));
    }

}

class RequestWrapController extends Controller {

    private $session = [];

    protected function get($name) {
        return $this->session[$name] ?? null;
    }

    protected function set($name, $value) {
        $this->session[$name] = $value;
    }

    public function form() {
        return $this->wrap();
    }

}

class RequestWrapValidated extends Controller {

    use Validator;

    public function check($form) {
        return $this->validate($form);
    }

}
