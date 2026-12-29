<?php

namespace Tests\Feature;

use matrix\core\AppException;
use matrix\db\Model;
use matrix\web\member\ForgotSms;
use matrix\web\member\Login;
use matrix\web\member\Logout;
use matrix\web\member\Register;
use matrix\web\member\RegisterSms;
use matrix\web\member\ResetPassword;
use Tests\Support\DatabaseTestCase;

class MemberFlowTest extends DatabaseTestCase {

    private $alice;
    private $disabled;
    private $sms;

    protected function setUp(): void {
        parent::setUp();

        Model::enableAdministration();

        $_COOKIE = [];
        $this->sms = load_cfg('sms');

        // 沒有任何簡訊走外部網址：data: 回應模擬供應商失敗
        set_cfg('sms.method', 'mitake');
        set_cfg('sms.key', 'test');
        set_cfg('sms.url', 'data:,statuscode=9');

        $this->alice = model('Member')->insert(['username' => 'alice', 'password' => 'Alice123', 'mobile' => '0911111111', 'disabled' => false]);
        $this->disabled = model('Member')->insert(['username' => 'dis', 'password' => 'Dis12345', 'mobile' => '0922222222', 'disabled' => true]);
    }

    protected function tearDown(): void {
        foreach (['method', 'key', 'url'] as $key) {
            set_cfg("sms.{$key}", $this->sms[$key] ?? null);
        }

        $_COOKIE = [];
    }

    private function process($controller, array $form) {
        return (function () use ($form) {
            return $this->process($form);
        })->call($controller);
    }

    private function register(array $session = []) {
        $controller = new MemberFlowRegister();
        $controller->session['Register'] = $session + ['mobile' => '0933333333', 'code' => '123456', 'time' => time(), 'cooldown' => 60, 'data' => []];

        return $controller;
    }

    private function registerForm(array $override = []) {
        return $override + ['code' => '123456', 'password' => 'Pass1234', 'confirm' => 'Pass1234', 'agree' => 'agree'];
    }

    private function members($mobile) {
        return model('Member')->query(['mobile' => $mobile]);
    }

    private function logTypes($memberId) {
        $statement = self::pdo()->prepare('SELECT type FROM base_member_log WHERE member_id = ? ORDER BY id');
        $statement->execute([$memberId]);

        return array_map('intval', $statement->fetchAll(\PDO::FETCH_COLUMN));
    }

    private function reset_($memberId) {
        $controller = new MemberFlowResetPassword();
        $controller->session['Forgot'] = ['member_id' => $memberId, 'code' => '123456', 'time' => time()];

        return $controller;
    }

    public function testRegisterCreatesMemberWhoCanBeVerified() {
        $controller = $this->register();

        $result = $this->process($controller, $this->registerForm());

        $this->assertSame(['success' => true, 'message' => i18n('common.register-success')], $result);
        $this->assertArrayNotHasKey('Register', $controller->session);

        $member = $this->members('0933333333')[0];

        $this->assertSame('0933333333', $member['username']);
        $this->assertFalse($member['disabled']);
        $this->assertTrue(password_verify('Pass1234', $member['password']));
    }

    /**
     * @dataProvider rejectedRegistrations
     */
    public function testRegisterRejects($session, $form, $error) {
        $controller = $this->register($session);

        $this->assertSame(['error' => $error], $this->process($controller, $this->registerForm($form)));
        $this->assertSame([], $this->members('0933333333'));
        $this->assertArrayHasKey('Register', $controller->session);
    }

    public function rejectedRegistrations() {
        return [
            'expired code' => [['time' => 1000000000], [], 'error.verification-code-timeout'],
            'weak password' => [[], ['password' => 'abc', 'confirm' => 'abc'], 'error.invalid-password'],
            'array password' => [[], ['password' => ['Pass1234'], 'confirm' => ['Pass1234']], 'error.invalid-password'],
            'confirm mismatch' => [[], ['confirm' => 'Pass12345'], 'error.password-not-confirmed'],
        ];
    }

    public function testRegisterRequiresAgreement() {
        try {
            $this->process($this->register(), $this->registerForm(['agree' => null]));
            $this->fail('exception expected');
        } catch (AppException $exception) {
            $this->assertSame('error.agreement-required', $exception->getError());
        }

        $this->assertSame([], $this->members('0933333333'));
    }

    public function testRegisterRefusesMobileTakenAfterTheCodeWasSent() {
        try {
            $this->process($this->register(['mobile' => '0911111111']), $this->registerForm());
            $this->fail('exception expected');
        } catch (AppException $exception) {
            $this->assertSame('error.mobile-exists', $exception->getError());
        }

        $this->assertCount(1, $this->members('0911111111'));
    }

    public function testResetPasswordChangesPasswordAndLogs() {
        $result = $this->process($this->reset_($this->alice['id']), ['code' => '123456', 'password' => 'Fresh123', 'confirm' => 'Fresh123']);

        $this->assertTrue($result['success']);
        $this->assertTrue(password_verify('Fresh123', model('Member')->get($this->alice['id'])['password']));
        $this->assertSame([5], $this->logTypes($this->alice['id']));
    }

    /**
     * @dataProvider rejectedResets
     */
    public function testResetPasswordRejects($form, $error) {
        $form += ['code' => '123456', 'password' => 'Fresh123', 'confirm' => 'Fresh123'];

        $this->assertSame(['error' => $error], $this->process($this->reset_($this->alice['id']), $form));
        $this->assertTrue(password_verify('Alice123', model('Member')->get($this->alice['id'])['password']));
        $this->assertSame([], $this->logTypes($this->alice['id']));
    }

    public function rejectedResets() {
        return [
            'weak password' => [['password' => 'abc', 'confirm' => 'abc'], 'error.invalid-password'],
            'array password' => [['password' => ['Fresh123'], 'confirm' => ['Fresh123']], 'error.invalid-password'],
            'confirm mismatch' => [['confirm' => 'Other123'], 'error.password-not-confirmed'],
        ];
    }

    public function testResetPasswordForRemovedMember() {
        $result = $this->process($this->reset_(999999999), ['code' => '123456', 'password' => 'Fresh123', 'confirm' => 'Fresh123']);

        $this->assertSame(['error' => 'error.member-not-found'], $result);
    }

    public function testDisabledMemberCannotLogIn() {
        $controller = new MemberFlowLogin();

        $this->assertSame(['error' => 'error.member-disabled'], $this->process($controller, ['username' => 'dis', 'password' => 'Dis12345']));
        $this->assertSame([], $controller->session);
        $this->assertSame([], $this->logTypes($this->disabled['id']));
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testRememberMeLoginStoresTokenAndLogoutRevokesIt() {
        $login = new MemberFlowLogin();

        $this->assertSame(['success' => true], $this->process($login, ['username' => 'alice', 'password' => 'Alice123', 'remember' => '1']));

        $files = glob(APP_DATA . 'matrix-m/*');

        $this->assertCount(1, $files);
        $this->assertSame($this->alice['id'], json_decode(file_get_contents($files[0]), true)['id']);

        $_COOKIE['matrix-m'] = basename($files[0]);

        $logout = new MemberFlowLogout();
        $logout->session = $login->session;

        $this->assertSame(['success' => true, 'type' => 'reload'], $this->process($logout, []));
        $this->assertArrayNotHasKey('Member', $logout->session);
        $this->assertSame([], glob(APP_DATA . 'matrix-m/*'));
        $this->assertSame([1, 2], $this->logTypes($this->alice['id']));
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testLoginWithoutRememberDropsPreviousToken() {
        $token = str_repeat('a', 64);
        create_folder(APP_DATA . 'matrix-m');
        file_put_contents(APP_DATA . "matrix-m/{$token}", '{}');
        $_COOKIE['matrix-m'] = $token;

        $this->process(new MemberFlowLogin(), ['username' => 'alice', 'password' => 'Alice123']);

        $this->assertFileDoesNotExist(APP_DATA . "matrix-m/{$token}");
    }

    public function testLogoutWithoutMemberWritesNothing() {
        $logout = new MemberFlowLogout();

        $this->assertSame(['success' => true, 'type' => 'reload'], $this->process($logout, []));
        $this->assertSame(0, (int) self::pdo()->query('SELECT COUNT(*) FROM base_member_log')->fetchColumn());
    }

    public function testForgotSmsReportsProviderFailure() {
        $controller = new MemberFlowForgotSms();

        $this->assertSame(['error' => 'error.sms-failed'], $this->process($controller, ['mobile' => '0911111111']));
        $this->assertSame([], $controller->session);
    }

    public function testRegisterSmsReportsProviderFailure() {
        $controller = new MemberFlowRegisterSms();

        $this->assertSame(['error' => 'error.sms-failed'], $this->process($controller, ['mobile' => '0933333333']));
        $this->assertSame([], $controller->session);
    }

    public function testMemberEndpointsOnlyAcceptPostToTheirOwnPath() {
        foreach ([Login::class, Logout::class, Register::class, RegisterSms::class, ForgotSms::class, ResetPassword::class] as $class) {
            $controller = (new $class())->name('/member/x')->path('/member/x');

            $this->assertTrue($controller->method('POST')->available(), $class);
            $this->assertFalse($controller->method('GET')->available(), $class);
            $this->assertFalse($controller->method('POST')->path('/member/x/1')->available(), $class);
        }
    }

}

trait MemberFlowSession {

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

class MemberFlowRegister extends Register {

    use MemberFlowSession;

}

class MemberFlowResetPassword extends ResetPassword {

    use MemberFlowSession;

}

class MemberFlowLogin extends Login {

    use MemberFlowSession;

}

class MemberFlowLogout extends Logout {

    use MemberFlowSession;

}

class MemberFlowForgotSms extends ForgotSms {

    use MemberFlowSession;

}

class MemberFlowRegisterSms extends RegisterSms {

    use MemberFlowSession;

}
