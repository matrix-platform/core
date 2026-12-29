<?php

namespace Tests\Feature;

use matrix\db\Model;
use matrix\web\member\Login;
use matrix\web\member\Register;
use matrix\web\member\ResetPassword;
use matrix\web\member\VerificationCode;
use matrix\web\Security;
use Tests\Support\DatabaseTestCase;

class LoginThrottleTest extends DatabaseTestCase {

    private $saved = [];
    private $alice;
    private $bob;
    private $boss;

    protected function setUp(): void {
        if ($this->getName(false) === 'testFailuresAreCountedPerRemoteAddress') {
            define('REMOTE_ADDR', '10.1.2.3');
        }

        parent::setUp();

        Model::enableAdministration();

        $this->alice = model('Member')->insert(['username' => 'alice', 'password' => 'Alice123', 'mobile' => '0911111111', 'disabled' => false]);
        $this->bob = model('Member')->insert(['username' => 'bob', 'password' => 'Bob12345', 'mobile' => '0922222222', 'disabled' => false]);
        $this->boss = model('User')->insert(['id' => 5000, 'username' => 'boss', 'password' => 'Boss1234', 'begin_date' => '2020-01-01', 'disabled' => false]);
    }

    protected function tearDown(): void {
        foreach ($this->saved as $token => $value) {
            set_cfg($token, $value);
        }

        $this->saved = [];
    }

    private function config($token, $value) {
        if (!array_key_exists($token, $this->saved)) {
            $this->saved[$token] = cfg($token);
        }

        set_cfg($token, $value);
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

        return trim($output);
    }

    private function process($controller, array $form) {
        return (function () use ($form) {
            return $this->process($form);
        })->call($controller);
    }

    private function backendLogin() {
        return require APP_HOME . 'controller/backend/user/login.php';
    }

    private function memberFailures($conditions = []) {
        return $this->countLogs('base_member_log', $conditions);
    }

    private function userFailures($conditions = []) {
        return $this->countLogs('base_user_log', $conditions);
    }

    private function countLogs($table, $conditions) {
        $sql = "SELECT COUNT(*) FROM {$table} WHERE type = 4";
        $bindings = [];

        foreach ($conditions as $name => $value) {
            $sql .= " AND {$name} = ?";
            $bindings[] = $value;
        }

        $statement = self::pdo()->prepare($sql);
        $statement->execute($bindings);

        return (int) $statement->fetchColumn();
    }

    private function insertFailures($table, $column, $id, $count, $ip = '127.0.0.1', $secondsAgo = 0) {
        $statement = self::pdo()->prepare("INSERT INTO {$table} (id, {$column}, type, ip, create_time) VALUES (nextval('base_id'), ?, 4, ?, ?)");

        for ($i = 0; $i < $count; $i++) {
            $statement->execute([$id, $ip, date('Y-m-d H:i:s', time() - $secondsAgo)]);
        }
    }

    private function ageLogs($table, $seconds) {
        self::pdo()->prepare("UPDATE {$table} SET create_time = ?")->execute([date('Y-m-d H:i:s', time() - $seconds)]);
    }

    private function loginFailedMessage() {
        return i18n('error.login-failed');
    }

    public function testDefaultThresholds() {
        $this->assertSame(10, cfg('security.ip-count'));
        $this->assertSame(900, cfg('security.ip-seconds'));
        $this->assertSame(5, cfg('security.member-count'));
        $this->assertSame(900, cfg('security.member-seconds'));
        $this->assertSame(5, cfg('security.user-count'));
        $this->assertSame(900, cfg('security.user-seconds'));
        $this->assertSame(5, cfg('security.verification-attempts'));
    }

    public function testMemberWrongPasswordIsLoggedWithClientAddress() {
        $output = $this->handle(new Login(), ['username' => 'alice', 'password' => 'wrong']);

        $this->assertSame($this->loginFailedMessage(), $output);
        $this->assertSame(1, $this->memberFailures(['member_id' => $this->alice['id'], 'ip' => '127.0.0.1']));
    }

    public function testMemberLockedAfterFiveFailures() {
        for ($i = 1; $i <= 4; $i++) {
            $this->handle(new Login(), ['username' => 'alice', 'password' => "wrong{$i}"]);
        }

        $probe = new LoginThrottleProbe();

        $this->assertSame(4, $this->memberFailures(['member_id' => $this->alice['id']]));
        $this->assertFalse($probe->locked(table('MemberLog'), ['member_id' => $this->alice['id']], 'member'));

        $this->handle(new Login(), ['username' => 'alice', 'password' => 'wrong5']);

        $this->assertTrue($probe->locked(table('MemberLog'), ['member_id' => $this->alice['id']], 'member'));

        $result = $this->process(new Login(), ['username' => 'alice', 'password' => 'Alice123']);

        $this->assertSame(['error' => 'error.login-failed'], $result);
        $this->assertSame(5, $this->memberFailures(['member_id' => $this->alice['id']]));
    }

    public function testLockedMemberGetsSameOutputAsWrongPassword() {
        $wrong = $this->handle(new Login(), ['username' => 'alice', 'password' => 'nope']);

        $this->insertFailures('base_member_log', 'member_id', $this->alice['id'], 4);

        $locked = $this->handle(new Login(), ['username' => 'alice', 'password' => 'Alice123']);

        $this->assertSame($wrong, $locked);
        $this->assertSame(5, $this->memberFailures(['member_id' => $this->alice['id']]));
    }

    public function testMemberLockDoesNotAffectOtherMembers() {
        $this->insertFailures('base_member_log', 'member_id', $this->alice['id'], 5, '10.9.9.9');

        $this->handle(new Login(), ['username' => 'bob', 'password' => 'wrong']);

        $this->assertSame(1, $this->memberFailures(['member_id' => $this->bob['id']]));
        $this->assertSame(['error' => 'error.login-failed'], $this->process(new Login(), ['username' => 'alice', 'password' => 'Alice123']));
    }

    public function testMemberFailuresOutsideWindowAreIgnored() {
        $this->insertFailures('base_member_log', 'member_id', $this->alice['id'], 20, '127.0.0.1', 901);

        $probe = new LoginThrottleProbe();

        $this->assertFalse($probe->locked(table('MemberLog'), ['member_id' => $this->alice['id']], 'member'));
        $this->assertFalse($probe->locked(table('MemberLog'), ['ip' => '127.0.0.1'], 'ip'));

        $this->handle(new Login(), ['username' => 'alice', 'password' => 'wrong']);

        $this->assertSame(21, $this->memberFailures(['member_id' => $this->alice['id']]));
    }

    public function testMemberLockExpiresWhenFailuresAgeOut() {
        $this->insertFailures('base_member_log', 'member_id', $this->alice['id'], 5);

        $probe = new LoginThrottleProbe();

        $this->assertTrue($probe->locked(table('MemberLog'), ['member_id' => $this->alice['id']], 'member'));

        $this->ageLogs('base_member_log', 899);
        $this->assertTrue($probe->locked(table('MemberLog'), ['member_id' => $this->alice['id']], 'member'));

        $this->ageLogs('base_member_log', 901);
        $this->assertFalse($probe->locked(table('MemberLog'), ['member_id' => $this->alice['id']], 'member'));
    }

    public function testSuccessfulLoginRecordsDoNotCountAsFailures() {
        $statement = self::pdo()->prepare("INSERT INTO base_member_log (id, member_id, type, ip, create_time) VALUES (nextval('base_id'), ?, 1, '127.0.0.1', ?)");

        for ($i = 0; $i < 20; $i++) {
            $statement->execute([$this->alice['id'], date('Y-m-d H:i:s')]);
        }

        $probe = new LoginThrottleProbe();

        $this->assertFalse($probe->locked(table('MemberLog'), ['member_id' => $this->alice['id']], 'member'));
        $this->assertFalse($probe->locked(table('MemberLog'), ['ip' => '127.0.0.1'], 'ip'));
    }

    public function testUnknownMemberIsLoggedAsZeroAndCountsTowardsIpLock() {
        for ($i = 0; $i < 10; $i++) {
            $output = $this->handle(new Login(), ['username' => "ghost{$i}", 'password' => 'x']);

            $this->assertSame($this->loginFailedMessage(), $output);
        }

        $this->assertSame(10, $this->memberFailures(['member_id' => 0, 'ip' => '127.0.0.1']));

        $result = $this->process(new Login(), ['username' => 'bob', 'password' => 'Bob12345']);

        $this->assertSame(['error' => 'error.login-failed'], $result);
        $this->assertSame(0, $this->memberFailures(['member_id' => $this->bob['id']]));
    }

    public function testIpLockAtTenFailuresAcrossAccounts() {
        $this->insertFailures('base_member_log', 'member_id', $this->alice['id'], 4);
        $this->insertFailures('base_member_log', 'member_id', 0, 5);

        $this->handle(new Login(), ['username' => 'bob', 'password' => 'wrong']);

        $this->assertSame(1, $this->memberFailures(['member_id' => $this->bob['id']]));

        $this->handle(new Login(), ['username' => 'bob', 'password' => 'wrong']);

        $this->assertSame(1, $this->memberFailures(['member_id' => $this->bob['id']]));
    }

    public function testFailuresFromOtherAddressesDoNotLockThisAddress() {
        $this->insertFailures('base_member_log', 'member_id', 0, 50, '10.0.0.2');

        $this->handle(new Login(), ['username' => 'bob', 'password' => 'wrong']);

        $this->assertSame(1, $this->memberFailures(['member_id' => $this->bob['id'], 'ip' => '127.0.0.1']));
    }

    public function testIpLockingCanBeDisabled() {
        $this->config('security.ip-seconds', 0);

        $this->insertFailures('base_member_log', 'member_id', 0, 30);

        $this->handle(new Login(), ['username' => 'bob', 'password' => 'wrong']);

        $this->assertSame(1, $this->memberFailures(['member_id' => $this->bob['id']]));
    }

    public function testMemberLockingCanBeDisabled() {
        $this->config('security.member-count', 0);

        $this->insertFailures('base_member_log', 'member_id', $this->alice['id'], 8, '10.0.0.3');

        $this->handle(new Login(), ['username' => 'alice', 'password' => 'wrong']);

        $this->assertSame(9, $this->memberFailures(['member_id' => $this->alice['id']]));
    }

    public function testApiLoginSharesMemberLock() {
        $this->insertFailures('base_member_log', 'member_id', $this->alice['id'], 5, '10.0.0.4');

        $result = $this->process(new \matrix\web\api\member\Login(), ['username' => 'alice', 'password' => 'Alice123']);

        $this->assertSame(['error' => 'error.login-failed'], $result);
        $this->assertSame(0, (int) self::pdo()->query('SELECT COUNT(*) FROM base_auth_token')->fetchColumn());
    }

    public function testApiLoginSharesIpLock() {
        $this->insertFailures('base_member_log', 'member_id', 0, 10);

        $result = $this->process(new \matrix\web\api\member\Login(), ['username' => 'bob', 'password' => 'Bob12345']);

        $this->assertSame(['error' => 'error.login-failed'], $result);
    }

    public function testApiLoginFailureIsLoggedAndSucceedsBelowThreshold() {
        $this->insertFailures('base_member_log', 'member_id', $this->bob['id'], 3);

        $output = $this->handle(new \matrix\web\api\member\Login(), ['username' => 'bob', 'password' => 'wrong']);

        $this->assertSame($this->loginFailedMessage(), $output);
        $this->assertSame(4, $this->memberFailures(['member_id' => $this->bob['id']]));

        $result = $this->process(new \matrix\web\api\member\Login(), ['username' => 'bob', 'password' => 'Bob12345']);

        $this->assertTrue($result['success']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $result['token']);
    }

    public function testBackendUserLockedAfterFiveFailures() {
        for ($i = 1; $i <= 5; $i++) {
            $output = $this->handle($this->backendLogin(), ['username' => 'boss', 'password' => "bad{$i}", 'timestamp' => "t{$i}"]);

            $this->assertSame($this->loginFailedMessage(), $output);
        }

        $this->assertSame(5, $this->userFailures(['user_id' => 5000, 'ip' => '127.0.0.1']));

        $result = $this->process($this->backendLogin(), ['username' => 'boss', 'password' => 'Boss1234', 'timestamp' => 'final']);

        $this->assertSame(['error' => 'error.login-failed'], $result);
        $this->assertSame(5, $this->userFailures(['user_id' => 5000]));
    }

    public function testBackendUserLockUsesOwnThreshold() {
        $this->config('security.user-count', 2);

        $this->insertFailures('base_user_log', 'user_id', 5000, 2, '10.0.0.5');

        $this->assertSame(['error' => 'error.login-failed'], $this->process($this->backendLogin(), ['username' => 'boss', 'password' => 'Boss1234', 'timestamp' => 'x']));

        $this->config('security.user-seconds', 0);

        $result = $this->process($this->backendLogin(), ['username' => 'boss', 'password' => 'wrong', 'timestamp' => 'y']);

        $this->assertSame('error.login-failed', $result['error']);
        $this->assertSame('error.php', $result['view']);
        $this->assertSame(3, $this->userFailures(['user_id' => 5000]));
    }

    public function testBackendUserFailuresOutsideWindowAreIgnored() {
        $this->insertFailures('base_user_log', 'user_id', 5000, 9, '127.0.0.1', 1000);

        $result = $this->process($this->backendLogin(), ['username' => 'boss', 'password' => 'wrong', 'timestamp' => 'z']);

        $this->assertSame('error.php', $result['view']);
        $this->assertSame(10, $this->userFailures(['user_id' => 5000]));
    }

    public function testBackendUnknownUserCountsTowardsIpLock() {
        $first = $this->handle($this->backendLogin(), ['username' => 'ghost', 'password' => 'x', 'timestamp' => 'a']);
        $second = $this->handle($this->backendLogin(), ['username' => 'boss', 'password' => 'bad', 'timestamp' => 'b']);

        $this->assertSame($first, $second);
        $this->assertSame(1, $this->userFailures(['user_id' => 0, 'ip' => '127.0.0.1']));

        for ($i = 0; $i < 8; $i++) {
            $this->handle($this->backendLogin(), ['username' => "ghost{$i}", 'password' => 'x', 'timestamp' => "g{$i}"]);
        }

        $this->assertSame(10, $this->userFailures(['ip' => '127.0.0.1']));

        $result = $this->process($this->backendLogin(), ['username' => 'boss', 'password' => 'Boss1234', 'timestamp' => 'final']);

        $this->assertSame(['error' => 'error.login-failed'], $result);
        $this->assertSame(10, $this->userFailures([]));
    }

    public function testBackendAndMemberLogsAreCountedSeparately() {
        $this->insertFailures('base_member_log', 'member_id', 0, 10);

        $result = $this->process($this->backendLogin(), ['username' => 'boss', 'password' => 'wrong', 'timestamp' => 'q']);

        $this->assertSame('error.php', $result['view']);
        $this->assertSame(1, $this->userFailures(['user_id' => 5000]));
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testMemberCanStillLogInBelowThreshold() {
        ini_set('session.save_path', APP_DATA);

        $this->insertFailures('base_member_log', 'member_id', $this->alice['id'], 4);

        $result = $this->process(new Login(), ['username' => 'alice', 'password' => 'Alice123']);

        $this->assertSame(['success' => true], $result);
        $this->assertSame($this->alice['id'], $_SESSION['Member']['id']);
        $this->assertSame(1, (int) self::pdo()->query("SELECT COUNT(*) FROM base_member_log WHERE type = 1")->fetchColumn());

        session_write_close();
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testBackendUserCanStillLogInBelowThresholdAndTimestampCannotBeReplayed() {
        ini_set('session.save_path', APP_DATA);

        $this->insertFailures('base_user_log', 'user_id', 5000, 4);

        $result = $this->process($this->backendLogin(), ['username' => 'boss', 'password' => 'Boss1234', 'timestamp' => 'once']);

        $this->assertSame(['success' => true], $result);
        $this->assertSame(5000, $_SESSION['User']['id']);

        $replay = $this->process($this->backendLogin(), ['username' => 'boss', 'password' => 'Boss1234', 'timestamp' => 'once']);

        $this->assertSame(['error' => 'error.login-failed'], $replay);

        session_write_close();
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testFailuresAreCountedPerRemoteAddress() {
        $member = model('Member')->insert(['username' => 'carol', 'password' => 'Carol123', 'disabled' => false]);

        $this->insertFailures('base_member_log', 'member_id', 0, 10, '127.0.0.1');
        $this->insertFailures('base_user_log', 'user_id', 0, 10, '127.0.0.1');

        $this->handle(new Login(), ['username' => 'carol', 'password' => 'wrong']);
        $this->handle($this->backendLogin(), ['username' => 'nobody', 'password' => 'x', 'timestamp' => 't']);

        $this->assertSame(1, $this->memberFailures(['member_id' => $member['id'], 'ip' => '10.1.2.3']));
        $this->assertSame(1, $this->userFailures(['user_id' => 0, 'ip' => '10.1.2.3']));

        $this->insertFailures('base_member_log', 'member_id', 0, 9, '10.1.2.3');

        $this->assertSame(['error' => 'error.login-failed'], $this->process(new Login(), ['username' => 'carol', 'password' => 'Carol123']));
    }

    public function testVerificationCodeFormat() {
        $probe = new LoginThrottleCodeProbe();
        $codes = [];

        for ($i = 0; $i < 500; $i++) {
            $code = $probe->create();

            $this->assertIsString($code);
            $this->assertMatchesRegularExpression('/^\d{6}$/', $code);

            $codes[$code] = true;
        }

        $this->assertGreaterThan(450, count($codes));
    }

    public function testVerificationCodeAcceptsCorrectCode() {
        $probe = new LoginThrottleCodeProbe();
        $probe->session['Forgot'] = ['code' => '012345', 'member_id' => 1];

        $this->assertSame(['code' => '012345', 'member_id' => 1], $probe->verify('Forgot', '012345'));
        $this->assertNull($probe->verify('Missing', '012345'));
    }

    public function testVerificationCodeRejectsNonStringInput() {
        $probe = new LoginThrottleCodeProbe();
        $probe->session['Forgot'] = ['code' => '012345'];

        $this->assertNull($probe->verify('Forgot', 12345));
        $this->assertNull($probe->verify('Forgot', ['012345']));
        $this->assertNull($probe->verify('Forgot', null));
        $this->assertNull($probe->verify('Forgot', true));
        $this->assertSame(4, $probe->session['Forgot']['failures']);
    }

    public function testVerificationCodeIsDiscardedAfterMaxAttempts() {
        $probe = new LoginThrottleCodeProbe();
        $probe->session['Forgot'] = ['code' => '654321'];

        for ($i = 1; $i <= 4; $i++) {
            $this->assertNull($probe->verify('Forgot', '000000'));
            $this->assertSame($i, $probe->session['Forgot']['failures']);
        }

        $this->assertNotNull($probe->verify('Forgot', '654321'));
        $this->assertNull($probe->verify('Forgot', '000000'));
        $this->assertArrayNotHasKey('Forgot', $probe->session);
        $this->assertNull($probe->verify('Forgot', '654321'));
    }

    public function testVerificationAttemptsLimitIsConfigurable() {
        $this->config('security.verification-attempts', 2);

        $probe = new LoginThrottleCodeProbe();
        $probe->session['Register'] = ['code' => '111111'];

        $probe->verify('Register', '1');
        $probe->verify('Register', '2');

        $this->assertArrayNotHasKey('Register', $probe->session);
    }

    public function testVerificationAttemptsUnlimitedWhenZero() {
        $this->config('security.verification-attempts', 0);

        $probe = new LoginThrottleCodeProbe();
        $probe->session['Register'] = ['code' => '111111'];

        for ($i = 0; $i < 50; $i++) {
            $probe->verify('Register', '222222');
        }

        $this->assertSame(50, $probe->session['Register']['failures']);
        $this->assertNotNull($probe->verify('Register', '111111'));
    }

    public function testResetPasswordCannotBeBruteForced() {
        $reset = new LoginThrottleResetPassword();
        $reset->session['Forgot'] = ['member_id' => $this->alice['id'], 'code' => '424242', 'time' => time(), 'cooldown' => 60, 'mobile' => '0911***111'];

        for ($i = 0; $i < 5; $i++) {
            $result = $this->process($reset, ['code' => sprintf('%06d', $i), 'password' => 'Hacked123', 'confirm' => 'Hacked123']);

            $this->assertSame('error.verification-code-not-matched', $result['error']);
        }

        $result = $this->process($reset, ['code' => '424242', 'password' => 'Hacked123', 'confirm' => 'Hacked123']);

        $this->assertSame('error.verification-code-not-matched', $result['error']);
        $this->assertTrue(password_verify('Alice123', model('Member')->get($this->alice['id'])['password']));
    }

    public function testResetPasswordWithCorrectCodeAfterFewFailures() {
        $reset = new LoginThrottleResetPassword();
        $reset->session['Forgot'] = ['member_id' => $this->alice['id'], 'code' => '424242', 'time' => time(), 'cooldown' => 60, 'mobile' => '0911***111'];

        for ($i = 0; $i < 4; $i++) {
            $this->process($reset, ['code' => '000000', 'password' => 'NewPass123', 'confirm' => 'NewPass123']);
        }

        $result = $this->process($reset, ['code' => '424242', 'password' => 'NewPass123', 'confirm' => 'NewPass123']);

        $this->assertTrue($result['success']);
        $this->assertArrayNotHasKey('Forgot', $reset->session);
        $this->assertTrue(password_verify('NewPass123', model('Member')->get($this->alice['id'])['password']));
    }

    public function testRegisterCodeCannotBeBruteForced() {
        $register = new LoginThrottleRegister();
        $register->session['Register'] = ['mobile' => '0933333333', 'code' => '135790', 'time' => time(), 'cooldown' => 60, 'data' => []];

        for ($i = 0; $i < 5; $i++) {
            $this->process($register, ['code' => "99999{$i}", 'password' => 'Pass1234', 'confirm' => 'Pass1234', 'agree' => 'agree']);
        }

        $result = $this->process($register, ['code' => '135790', 'password' => 'Pass1234', 'confirm' => 'Pass1234', 'agree' => 'agree']);

        $this->assertSame('error.verification-code-not-matched', $result['error']);
        $this->assertSame(0, (int) self::pdo()->query("SELECT COUNT(*) FROM base_member WHERE mobile = '0933333333'")->fetchColumn());
    }

}

class LoginThrottleProbe {

    use Security;

    public function locked($table, $conditions, $type) {
        return $this->isLocked($table, $conditions, $type);
    }

}

trait LoginThrottleFakeSession {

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

class LoginThrottleCodeProbe {

    use LoginThrottleFakeSession, VerificationCode;

    public function create() {
        return $this->createVerificationCode();
    }

    public function verify($name, $code) {
        return $this->verifyCode($name, $code);
    }

}

class LoginThrottleResetPassword extends ResetPassword {

    use LoginThrottleFakeSession;

}

class LoginThrottleRegister extends Register {

    use LoginThrottleFakeSession;

}
