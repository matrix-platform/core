<?php

namespace Tests\Feature;

use matrix\db\Model;
use matrix\utility\Func;
use matrix\web\member\ForgotForm;
use matrix\web\member\ForgotSms;
use matrix\web\member\Login;
use matrix\web\member\RegisterForm;
use matrix\web\member\RegisterSms;
use matrix\web\member\ResetPassword;
use Tests\Support\DatabaseTestCase;

class SmsLimitTest extends DatabaseTestCase {

    private $saved = [];
    private $savedI18n = [];
    private $alice;
    private $disabled;

    protected function setUp(): void {
        parent::setUp();

        Model::enableAdministration();

        $this->config('system.sms-cooldown', 0);
        $this->translation('template/sms-limit.async', true);
        $this->translation('template/sms-limit.sender', 'noreply@example.test');

        @unlink(APP_DATA . 'sms-limit-notified');

        $this->alice = model('Member')->insert(['username' => 'alice', 'password' => 'Alice123', 'mobile' => '0911111111', 'disabled' => false]);
        $this->disabled = model('Member')->insert(['username' => 'dis', 'password' => 'Dis12345', 'mobile' => '0922222222', 'disabled' => true]);
    }

    protected function tearDown(): void {
        foreach ($this->saved as $token => $value) {
            set_cfg($token, $value);
        }

        foreach ($this->savedI18n as $token => $value) {
            set_i18n($token, $value);
        }

        $this->saved = [];
        $this->savedI18n = [];
    }

    private function config($token, $value) {
        if (!array_key_exists($token, $this->saved)) {
            $this->saved[$token] = cfg($token);
        }

        set_cfg($token, $value);
    }

    private function translation($token, $value) {
        if (!array_key_exists($token, $this->savedI18n)) {
            $this->savedI18n[$token] = i18n($token, false);

            if ($this->savedI18n[$token] === false) {
                $this->savedI18n[$token] = null;
            }
        }

        set_i18n($token, $value);
    }

    private function process($controller, array $form = []) {
        return (function () use ($form) {
            return $this->process($form);
        })->call($controller);
    }

    private function handle($controller, array $form) {
        $_GET = [];
        $_POST = $form;
        unset($_SERVER['CONTENT_TYPE']);

        $controller->method('POST');

        ob_start();

        try {
            (function () {
                $this->handle();
            })->call($controller);
        } finally {
            $output = ob_get_clean();
        }

        $values = (function () {
            return $this->values;
        })->call($controller->response());

        return trim($output) . json_encode($values['json'] ?? null, JSON_UNESCAPED_UNICODE);
    }

    private function register($mobile, $controller = null) {
        return $this->process($controller ?: new SmsLimitRegisterSms(), ['mobile' => $mobile]);
    }

    private function forgot($mobile, $controller = null) {
        return $this->process($controller ?: new SmsLimitForgotSms(), ['mobile' => $mobile]);
    }

    private function fakeSms($mobile, $count, $secondsAgo = 0, $ip = '10.9.9.9') {
        $statement = self::pdo()->prepare("INSERT INTO base_sms_log (id, receiver, content, response, ip, create_time, status) VALUES (nextval('base_id'), ?, 'x', 'ok', ?, ?, 0)");

        for ($i = 0; $i < $count; $i++) {
            $statement->execute([$mobile, $ip, date('Y-m-d H:i:s', time() - $secondsAgo)]);
        }
    }

    private function smsCount($mobile = null) {
        if ($mobile === null) {
            return (int) self::pdo()->query('SELECT COUNT(*) FROM base_sms_log')->fetchColumn();
        }

        $statement = self::pdo()->prepare('SELECT COUNT(*) FROM base_sms_log WHERE receiver = ?');
        $statement->execute([$mobile]);

        return (int) $statement->fetchColumn();
    }

    private function lastSmsCode($mobile) {
        $statement = self::pdo()->prepare('SELECT content FROM base_sms_log WHERE receiver = ? ORDER BY id DESC LIMIT 1');
        $statement->execute([$mobile]);

        $content = $statement->fetchColumn();

        return preg_match('/\b(\d{6})\b/', (string) $content, $matches) ? $matches[1] : null;
    }

    private function mailCount() {
        return (int) self::pdo()->query('SELECT COUNT(*) FROM base_mail_log')->fetchColumn();
    }

    public function testDefaults() {
        $this->assertSame(3, cfg('security.sms-mobile-hourly'));
        $this->assertSame(10, cfg('security.sms-mobile-daily'));
        $this->assertSame(10, cfg('security.sms-site-hourly'));
        $this->assertSame('/^09\d{8}$/D', cfg('frontend.mobile-pattern'));
    }

    public function testRegisterSmsIsSentThroughSandboxProvider() {
        $controller = new SmsLimitRegisterSms();
        $result = $this->register('0912345678', $controller);

        $this->assertTrue($result['success']);
        $this->assertSame(1, $this->smsCount('0912345678'));
        $this->assertSame($controller->session['Register']['code'], $this->lastSmsCode('0912345678'));
        $this->assertSame('127.0.0.1', self::pdo()->query('SELECT ip FROM base_sms_log')->fetchColumn());
    }

    /**
     * @dataProvider invalidMobiles
     */
    public function testRegisterRejectsInvalidMobile($mobile) {
        $this->assertSame('error.invalid-mobile', $this->register($mobile)['error']);
        $this->assertSame(0, $this->smsCount());
    }

    public function invalidMobiles() {
        return [
            'international' => ['+886912345678'],
            'missing leading zero' => ['912345678'],
            'too long' => ['09123456789'],
            'too short' => ['091234567'],
            'letters' => ['abc'],
            'array' => [['0912345678']],
            'integer' => [912345678],
            'premium prefix' => ['0204123456'],
        ];
    }

    public function testRegisterRequiresMobile() {
        $this->assertSame('error.mobile-required', $this->process(new SmsLimitRegisterSms(), [])['error']);
    }

    public function testPerMobileHourlyLimit() {
        $this->fakeSms('0933333333', 2);

        $this->assertTrue($this->register('0933333333')['success']);
        $this->assertSame('error.retry-sms-later', $this->register('0933333333')['error']);
        $this->assertSame(3, $this->smsCount('0933333333'));
        $this->assertTrue($this->register('0944444444')['success']);
    }

    public function testPerMobileHourlyWindowSlides() {
        $this->fakeSms('0933333333', 3, 3601);

        $this->assertTrue($this->register('0933333333')['success']);
    }

    public function testPerMobileDailyLimit() {
        $this->fakeSms('0955555555', 10, 5 * 3600);

        $this->assertSame('error.retry-sms-later', $this->register('0955555555')['error']);
        $this->assertSame(10, $this->smsCount('0955555555'));
    }

    public function testPerMobileDailyLimitIgnoresYesterday() {
        $this->fakeSms('0955555555', 10, 86401);

        $this->assertTrue($this->register('0955555555')['success']);
    }

    public function testPerMobileDailyLimitCountsMixedWindows() {
        $this->fakeSms('0955555555', 8, 7200);
        $this->fakeSms('0955555555', 1);

        $this->assertTrue($this->register('0955555555')['success']);
        $this->assertSame('error.retry-sms-later', $this->register('0955555555')['error']);
    }

    public function testPerMobileLimitsCanBeDisabled() {
        $this->config('security.sms-mobile-hourly', 0);
        $this->config('security.sms-mobile-daily', 0);

        $this->fakeSms('0933333333', 9, 0, '10.1.1.1');

        $this->assertTrue($this->register('0933333333')['success']);
    }

    public function testSiteHourlyLimit() {
        $this->fakeSms('0966666666', 9, 0, '10.1.1.1');

        $this->assertTrue($this->register('0977777777')['success']);
        $this->assertSame('error.retry-sms-later', $this->register('0988888888')['error']);
        $this->assertSame('error.retry-sms-later', $this->forgot('0911111111')['error']);
        $this->assertSame(10, $this->smsCount());
        $this->assertFileExists(APP_DATA . 'sms-limit-notified');
    }

    public function testSiteHourlyLimitIgnoresOlderMessages() {
        $this->fakeSms('0966666666', 10, 3700, '10.1.1.1');

        $this->assertTrue($this->register('0988888888')['success']);
        $this->assertFileDoesNotExist(APP_DATA . 'sms-limit-notified');
    }

    public function testSiteLimitCanBeDisabled() {
        $this->config('security.sms-site-hourly', 0);
        $this->config('security.sms-mobile-hourly', 0);
        $this->config('security.sms-mobile-daily', 0);

        $this->fakeSms('0966666666', 30, 0, '10.1.1.1');

        $this->assertTrue($this->register('0966666666')['success']);
    }

    public function testSiteLimitNotificationMailIsSentOncePerHour() {
        $this->translation('template/sms-limit.to', 'ops@example.test');

        $this->fakeSms('0966666666', 10, 0, '10.1.1.1');

        $this->register('0988888888');

        $mail = self::pdo()->query('SELECT receiver, subject, content, status FROM base_mail_log')->fetchAll(\PDO::FETCH_ASSOC);

        $this->assertCount(1, $mail);
        $this->assertSame('ops@example.test', $mail[0]['receiver']);
        $this->assertSame(i18n('template/sms-limit.subject'), $mail[0]['subject']);
        $this->assertStringContainsString('10', $mail[0]['content']);
        $this->assertSame(1, (int) $mail[0]['status']);

        $this->register('0988888888');
        $this->forgot('0911111111');

        $this->assertSame(1, $this->mailCount());

        touch(APP_DATA . 'sms-limit-notified', time() - 3700);
        clearstatcache();

        $this->register('0988888888');

        $this->assertSame(2, $this->mailCount());
        clearstatcache();
        $this->assertGreaterThan(time() - 60, filemtime(APP_DATA . 'sms-limit-notified'));
    }

    public function testSiteLimitWithoutRecipientOnlyTouchesMarker() {
        $this->fakeSms('0966666666', 10, 0, '10.1.1.1');

        $this->register('0988888888');

        $this->assertFileExists(APP_DATA . 'sms-limit-notified');
        $this->assertSame(0, $this->mailCount());
    }

    public function testSiteLimitNotificationSurvivesRolledBackRequest() {
        $this->fakeSms('0966666666', 10, 0, '10.1.1.1');

        $output = $this->handle(new SmsLimitRegisterSms(), ['mobile' => '0988888888']);

        $this->assertSame(i18n('error.retry-sms-later') . 'null', $output);
        $this->assertFileExists(APP_DATA . 'sms-limit-notified');
    }

    public function testIpCooldownBlocksSecondSms() {
        $this->config('system.sms-cooldown', 60);

        $this->fakeSms('0900000001', 1, 30, '127.0.0.1');

        $this->assertSame('error.retry-sms-later', $this->register('0912345678')['error']);
        $this->assertSame('error.retry-sms-later', $this->forgot('0911111111')['error']);
        $this->assertSame(1, $this->smsCount());
    }

    public function testIpCooldownExpires() {
        $this->config('system.sms-cooldown', 60);

        $this->fakeSms('0900000001', 1, 61, '127.0.0.1');
        $this->fakeSms('0900000001', 1, 0, '10.2.2.2');

        $this->assertTrue($this->register('0912345678')['success']);
    }

    public function testSessionCooldownBlocksResend() {
        $controller = new SmsLimitRegisterSms();
        $controller->session['Register'] = ['mobile' => '0912345678', 'code' => '111111', 'cooldown' => 60, 'time' => time() - 30];

        $this->assertSame('error.retry-sms-later', $this->register('0912345678', $controller)['error']);

        $controller->session['Register']['time'] = time() - 61;

        $this->assertTrue($this->register('0912345678', $controller)['success']);
        $this->assertNotSame('111111', $controller->session['Register']['code']);

        $forgot = new SmsLimitForgotSms();
        $forgot->session['Forgot'] = ['code' => '111111', 'cooldown' => 60, 'time' => time() - 10];

        $this->assertSame('error.retry-sms-later', $this->forgot('0911111111', $forgot)['error']);
    }

    public function testRegisterReportsExistingMobileWithoutSending() {
        $this->assertSame('error.mobile-exists', $this->register('0911111111')['error']);
        $this->assertSame(0, $this->smsCount());
    }

    public function testForgotResponseIsIdenticalForAllNumbers() {
        $responses = [];
        $controllers = [];

        foreach (['registered' => '0911111111', 'unregistered' => '0900000000', 'disabled' => '0922222222', 'malformed' => 'abc'] as $case => $mobile) {
            $controllers[$case] = new SmsLimitForgotSms();
            $responses[$case] = $this->forgot($mobile, $controllers[$case]);
        }

        $this->assertSame(['success' => true, 'message' => i18n('common.forgot-sms-success')], $responses['registered']);
        $this->assertCount(1, array_unique(array_map('serialize', $responses)));

        $this->assertSame(1, $this->smsCount());
        $this->assertSame(1, $this->smsCount('0911111111'));

        foreach ($controllers as $case => $controller) {
            $session = $controller->session['Forgot'];

            $this->assertSame(['member_id', 'code', 'mobile', 'cooldown', 'time'], array_keys($session), $case);
            $this->assertMatchesRegularExpression('/^\d{6}$/', $session['code'], $case);
        }

        $this->assertSame($this->alice['id'], $controllers['registered']->session['Forgot']['member_id']);
        $this->assertNull($controllers['unregistered']->session['Forgot']['member_id']);
        $this->assertNull($controllers['disabled']->session['Forgot']['member_id']);
        $this->assertSame('0911***111', $controllers['registered']->session['Forgot']['mobile']);
        $this->assertSame('0900***000', $controllers['unregistered']->session['Forgot']['mobile']);
        $this->assertSame('0922***222', $controllers['disabled']->session['Forgot']['mobile']);
        $this->assertNull($controllers['malformed']->session['Forgot']['mobile']);
    }

    public function testForgotOutputIsIdenticalThroughFullRequest() {
        $registered = $this->handle(new SmsLimitForgotSms(), ['mobile' => '0911111111']);
        $unregistered = $this->handle(new SmsLimitForgotSms(), ['mobile' => '0900000000']);

        $this->assertSame($registered, $unregistered);
        $this->assertStringContainsString(i18n('common.forgot-sms-success'), $registered);
        $this->assertSame(1, $this->smsCount());
    }

    public function testForgotRespectsPerMobileLimitSilently() {
        $this->fakeSms('0911111111', 3);

        $controller = new SmsLimitForgotSms();
        $result = $this->forgot('0911111111', $controller);

        $this->assertSame(['success' => true, 'message' => i18n('common.forgot-sms-success')], $result);
        $this->assertSame(3, $this->smsCount('0911111111'));
        $this->assertNull($controller->session['Forgot']['member_id']);
    }

    public function testResetWithUnregisteredSessionIsRejectedEvenWithCorrectCode() {
        $controller = new SmsLimitForgotSms();
        $this->forgot('0900000000', $controller);

        $reset = new SmsLimitResetPassword();
        $reset->session['Forgot'] = $controller->session['Forgot'];

        $result = $this->process($reset, ['code' => $reset->session['Forgot']['code'], 'password' => 'Abc12345', 'confirm' => 'Abc12345']);

        $this->assertSame('error.verification-code-not-matched', $result['error']);
    }

    public function testResetWithDisabledMemberSessionIsRejected() {
        $controller = new SmsLimitForgotSms();
        $this->forgot('0922222222', $controller);

        $reset = new SmsLimitResetPassword();
        $reset->session['Forgot'] = $controller->session['Forgot'];

        $result = $this->process($reset, ['code' => $reset->session['Forgot']['code'], 'password' => 'Abc12345', 'confirm' => 'Abc12345']);

        $this->assertSame('error.verification-code-not-matched', $result['error']);
        $this->assertTrue(password_verify('Dis12345', model('Member')->get($this->disabled['id'])['password']));
    }

    public function testResetWithSmsCodeSucceeds() {
        $controller = new SmsLimitForgotSms();
        $this->forgot('0911111111', $controller);

        $reset = new SmsLimitResetPassword();
        $reset->session['Forgot'] = $controller->session['Forgot'];

        $result = $this->process($reset, ['code' => $this->lastSmsCode('0911111111'), 'password' => 'Abc12345', 'confirm' => 'Abc12345']);

        $this->assertTrue($result['success']);
        $this->assertTrue(password_verify('Abc12345', model('Member')->get($this->alice['id'])['password']));
    }

    public function testResetCodeExpires() {
        $reset = new SmsLimitResetPassword();
        $reset->session['Forgot'] = ['member_id' => $this->alice['id'], 'code' => '123456', 'mobile' => '0911***111', 'cooldown' => 60, 'time' => time() - 301];

        $result = $this->process($reset, ['code' => '123456', 'password' => 'Abc12345', 'confirm' => 'Abc12345']);

        $this->assertSame('error.verification-code-timeout', $result['error']);
    }

    public function testForgotFormExposesOnlyMaskedMobile() {
        $this->config('system.sms-cooldown', 60);

        $sms = new SmsLimitForgotSms();
        $this->forgot('0911111111', $sms);

        $form = new SmsLimitForgotForm();
        $form->session['Forgot'] = $sms->session['Forgot'];

        $result = $this->process($form);

        $this->assertSame(['mobile' => '0911***111'], $result['member']);
        $this->assertGreaterThan(0, $result['time']);

        $encoded = json_encode($result);

        $this->assertStringNotContainsString($sms->session['Forgot']['code'], $encoded);
        $this->assertStringNotContainsString('0911111111', $encoded);
        $this->assertStringNotContainsString('$2y$', $encoded);
    }

    public function testForgotFormAfterCooldown() {
        $form = new SmsLimitForgotForm();
        $form->session['Forgot'] = ['member_id' => 1, 'code' => '123456', 'mobile' => '0911***111', 'cooldown' => 60, 'time' => time() - 120];

        $this->assertSame(['success' => true, 'member' => null, 'time' => 0], $this->process($form));
        $this->assertSame(['success' => true, 'member' => null, 'time' => 0], $this->process(new SmsLimitForgotForm()));
    }

    public function testRegisterFormDoesNotExposeCode() {
        $this->config('system.sms-cooldown', 60);

        $sms = new SmsLimitRegisterSms();
        $this->process($sms, ['mobile' => '0912345678', 'name' => 'Carol']);

        $sms->session['Register']['failures'] = 2;

        $form = new SmsLimitRegisterForm();
        $form->session['Register'] = $sms->session['Register'];

        $result = $this->process($form);

        $this->assertArrayNotHasKey('code', $result['register']);
        $this->assertArrayNotHasKey('failures', $result['register']);
        $this->assertSame('0912345678', $result['register']['mobile']);
        $this->assertSame('Carol', $result['register']['data']['name']);
        $this->assertStringNotContainsString($sms->session['Register']['code'], json_encode($result));
    }

    public function testMemberLoginErrorsAreIdentical() {
        $unknown = $this->handle(new Login(), ['username' => 'nobody', 'password' => 'x']);
        $wrong = $this->handle(new Login(), ['username' => 'alice', 'password' => 'wrong']);
        $disabled = $this->handle(new Login(), ['username' => 'dis', 'password' => 'wrong']);

        $this->assertSame(i18n('error.login-failed') . 'null', $unknown);
        $this->assertSame($unknown, $wrong);
        $this->assertSame($unknown, $disabled);

        $this->assertSame(
            ['view' => 'login-failed.php', 'error' => 'error.login-failed', 'member_id' => 0],
            $this->process(new Login(), ['username' => 'nobody', 'password' => 'x'])
        );
    }

    public function testMemberLoginTimingIsSimilar() {
        $measure = function ($username) {
            $start = microtime(true);

            for ($i = 0; $i < 3; $i++) {
                $this->process(new Login(), ['username' => $username, 'password' => 'wrong']);
            }

            return microtime(true) - $start;
        };

        $measure('alice');

        $unknown = $measure('nobody');
        $known = $measure('alice');

        $this->assertGreaterThan($known * 0.4, $unknown);
        $this->assertLessThan($known * 2.5, $unknown);
    }

    public function testApiLoginErrorsAreIdentical() {
        $unknown = $this->process(new \matrix\web\api\member\Login(), ['username' => 'nobody', 'password' => 'x']);
        $wrong = $this->process(new \matrix\web\api\member\Login(), ['username' => 'alice', 'password' => 'wrong']);
        $disabledWrong = $this->process(new \matrix\web\api\member\Login(), ['username' => 'dis', 'password' => 'wrong']);
        $disabledRight = $this->process(new \matrix\web\api\member\Login(), ['username' => 'dis', 'password' => 'Dis12345']);

        $this->assertSame('error.login-failed', $unknown['error']);
        $this->assertSame('error.login-failed', $wrong['error']);
        $this->assertSame('error.login-failed', $disabledWrong['error']);
        $this->assertSame('error.member-disabled', $disabledRight['error']);
        $this->assertSame(0, (int) self::pdo()->query('SELECT COUNT(*) FROM base_auth_token')->fetchColumn());
    }

    public function testBackendLoginErrorsAreIdentical() {
        model('User')->insert(['id' => 5001, 'username' => 'boss', 'password' => 'Boss1234', 'begin_date' => '2020-01-01', 'disabled' => false]);

        $unknown = $this->process(require APP_HOME . 'controller/backend/user/login.php', ['username' => 'ghost', 'password' => 'x', 'timestamp' => '1']);
        $wrong = $this->process(require APP_HOME . 'controller/backend/user/login.php', ['username' => 'boss', 'password' => 'bad', 'timestamp' => '2']);

        $this->assertSame($unknown, $wrong);
        $this->assertSame('error.login-failed', $unknown['error']);
    }

}

trait SmsLimitSandboxSms {

    protected function sendSms($mobile, $code) {
        $options = load_cfg('sms');
        $options['method'] = 'mitake';
        $options['key'] = '00000';
        $options['url'] = 'http://127.0.0.1:9/';
        $options['mobile'] = $mobile;
        $options['text'] = render(i18n(static::SMS_TEMPLATE), ['code' => $code]);

        return Func::send_sms($options);
    }

}

trait SmsLimitFakeSession {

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

    protected function regenerate() {
    }

}

class SmsLimitRegisterSms extends RegisterSms {

    use SmsLimitFakeSession, SmsLimitSandboxSms;

    const SMS_TEMPLATE = 'sms.register';

}

class SmsLimitForgotSms extends ForgotSms {

    use SmsLimitFakeSession, SmsLimitSandboxSms;

    const SMS_TEMPLATE = 'sms.forgot';

}

class SmsLimitResetPassword extends ResetPassword {

    use SmsLimitFakeSession;

}

class SmsLimitForgotForm extends ForgotForm {

    use SmsLimitFakeSession;

}

class SmsLimitRegisterForm extends RegisterForm {

    use SmsLimitFakeSession;

}
