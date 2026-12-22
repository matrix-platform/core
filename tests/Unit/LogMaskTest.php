<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

class LogMaskResponse {

    public $json;

    public function json($data) {
        $this->json = $data;
    }

}

class LogMaskController {

    private $response;

    public function __construct() {
        $this->response = new LogMaskResponse();
    }

    public function name() {
        return '/test/log-mask';
    }

    public function response() {
        return $this->response;
    }

    public function validation($error) {
        return null;
    }

}

class LogMaskTest extends TestCase {

    private const SECRETS = ['Pass中文123', 'NewPass456', 'Confirm789', '135790', 'tok-abc', 'shh', 'cap42', 'enc-data', 'enc-key'];

    private static function form() {
        return [
            'username' => 'admin',
            'password' => 'Pass中文123',
            'new-password' => 'NewPass456',
            'confirm_new_password' => 'Confirm789',
            'code' => '135790',
            'nested' => ['api_token' => 'tok-abc', 'deeper' => ['client_secret' => 'shh']],
            'captcha' => 'cap42',
            'DATA' => 'enc-data',
            'KEY' => 'enc-key',
            'mobile' => '0912345678',
            'list' => ['a', 'b'],
            'empty_password' => null,
        ];
    }

    private static function logs($name) {
        $text = '';

        foreach (glob(APP_LOG . "cli-{$name}*") ?: [] as $file) {
            $text .= file_get_contents($file);
        }

        return $text;
    }

    public function testMaskSensitiveReplacesSensitiveKeysRecursively() {
        $masked = mask_sensitive(self::form());

        $this->assertSame('admin', $masked['username']);
        $this->assertSame('0912345678', $masked['mobile']);
        $this->assertSame(['a', 'b'], $masked['list']);
        $this->assertNull($masked['empty_password']);

        foreach (['password', 'new-password', 'confirm_new_password', 'code', 'captcha', 'DATA', 'KEY'] as $key) {
            $this->assertSame('***', $masked[$key], $key);
        }

        $this->assertSame('***', $masked['nested']['api_token']);
        $this->assertSame('***', $masked['nested']['deeper']['client_secret']);
        $this->assertSame('x', mask_sensitive('x'));
        $this->assertNull(mask_sensitive(null));
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testErrorResponseLogDoesNotContainSecrets() {
        $controller = new LogMaskController();
        $form = self::form();
        $result = ['error' => 'error.login-failed', 'token' => 'tok-abc'];

        ob_start();
        require APP_HOME . 'view/native/error.php';
        ob_end_clean();

        $log = self::logs('error-response');

        $this->assertStringContainsString('/test/log-mask', $log);
        $this->assertStringContainsString('admin', $log);

        foreach (self::SECRETS as $secret) {
            $this->assertStringNotContainsString(json_encode($secret), $log, $secret);
            $this->assertStringNotContainsString($secret, $log, $secret);
        }
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testValidationLogDoesNotContainSecrets() {
        $controller = new LogMaskController();
        $form = self::form();
        $result = [['name' => 'password', 'type' => 'required']];

        require APP_HOME . 'view/native/validation.php';

        $log = self::logs('validation');

        $this->assertStringContainsString('/test/log-mask', $log);
        $this->assertSame('validation', $controller->response()->json['type']);

        foreach (self::SECRETS as $secret) {
            $this->assertStringNotContainsString($secret, $log, $secret);
        }
    }

}
