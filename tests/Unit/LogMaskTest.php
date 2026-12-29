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

    private const SECRETS = ['Pass中文123', 'NewPass456', 'Confirm789', '135790', 'tok-abc', 'shh', 'cap42', 'enc-data', 'enc-key', 'OldPass321', 'Repeat654', 'sms-sec'];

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
            'current' => 'OldPass321',
            'confirm' => 'Repeat654',
            'screct' => 'sms-sec',
            'current_page' => 3,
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
        $this->assertSame(3, $masked['current_page']);
        $this->assertSame(['a', 'b'], $masked['list']);
        $this->assertNull($masked['empty_password']);

        foreach (['password', 'new-password', 'confirm_new_password', 'code', 'captcha', 'DATA', 'KEY', 'current', 'confirm'] as $key) {
            $this->assertSame('***', $masked[$key], $key);
        }

        $this->assertSame('***', $masked['nested']['api_token']);
        $this->assertSame('***', $masked['nested']['deeper']['client_secret']);
        $this->assertSame('x', mask_sensitive('x'));
        $this->assertNull(mask_sensitive(null));
    }

    /**
     * 網站以自己的 cfg/system.php 覆寫，整個值取代預設。
     *
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testFieldsAreConfigurable() {
        load_bundle('cfg/system', 'masked-fields', '| Pin | a.c');
        load_bundle('cfg/system', 'masked-keywords', 'id-no');

        $form = ['PIN' => '1', 'pins' => '2', 'abc' => '3', 'member_ID-No' => '4', 'password' => '5'];

        $this->assertSame(['PIN' => '***', 'pins' => '2', 'abc' => '3', 'member_ID-No' => '***', 'password' => '5'], mask_sensitive($form));

        load_bundle('cfg/system', 'masked-keywords', ['pass', 'id-no']);

        $this->assertSame(['PIN' => '***', 'pins' => '2', 'abc' => '3', 'member_ID-No' => '***', 'password' => '***'], mask_sensitive($form));

        load_bundle('cfg/system', 'masked-fields', '');
        load_bundle('cfg/system', 'masked-keywords');

        $this->assertSame($form, mask_sensitive($form));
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
