<?php

namespace Tests\Feature;

use matrix\db\Model;
use matrix\web\Controller;
use matrix\web\member\Login;
use matrix\web\member\Logout;
use matrix\web\member\OAuthLogin;
use matrix\web\MemberAware;
use matrix\web\VendorAware;
use Tests\Support\DatabaseTestCase;

class SessionFixationTest extends DatabaseTestCase {

    private $alice;
    private $vendor;
    private $user;

    protected function setUp(): void {
        parent::setUp();

        Model::enableAdministration();

        create_folder(APP_DATA . 'sessions');
        ini_set('session.save_path', APP_DATA . 'sessions');

        $_COOKIE = [];

        $this->alice = model('Member')->insert(['username' => 'alice', 'password' => 'Alice123', 'disabled' => false]);
        $this->vendor = model('Vendor')->insert(['username' => 'shop', 'password' => 'Shop1234', 'disabled' => false]);
        $this->user = model('User')->insert(['id' => 5000, 'username' => 'boss', 'password' => 'Boss1234', 'begin_date' => '2020-01-01', 'disabled' => false]);
    }

    protected function tearDown(): void {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
    }

    private function sessionFile($id) {
        return APP_DATA . "sessions/sess_{$id}";
    }

    private function fixate($data = '') {
        $id = 'fixated' . bin2hex(random_bytes(10));

        file_put_contents($this->sessionFile($id), $data);

        $_COOKIE['matrix'] = $id;

        return $id;
    }

    private function process($controller, array $form = []) {
        return (function () use ($form) {
            return $this->process($form);
        })->call($controller);
    }

    private function assertRegenerated($old) {
        $this->assertSame(PHP_SESSION_ACTIVE, session_status());
        $this->assertSame('matrix', session_name());
        $this->assertNotSame($old, session_id());
        $this->assertFileDoesNotExist($this->sessionFile($old));

        $params = session_get_cookie_params();

        $this->assertTrue($params['httponly']);
        $this->assertSame('/', $params['path']);
        $this->assertSame('1', ini_get('session.use_strict_mode'));
    }

    private function storedSession() {
        $id = session_id();

        session_write_close();

        return file_get_contents($this->sessionFile($id));
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testUnknownSessionIdIsRejected() {
        $attacker = 'attacker' . bin2hex(random_bytes(10));

        $_COOKIE['matrix'] = $attacker;

        $probe = new SessionFixationMemberProbe();

        $this->assertNull($probe->read('anything'));
        $this->assertSame(PHP_SESSION_ACTIVE, session_status());
        $this->assertNotSame($attacker, session_id());

        session_write_close();

        $this->assertFileDoesNotExist($this->sessionFile($attacker));
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testExistingSessionIdIsReusedBeforeLogin() {
        $id = $this->fixate('Cart|s:3:"abc";');

        $probe = new SessionFixationMemberProbe();

        $this->assertSame('abc', $probe->read('Cart'));
        $this->assertSame($id, session_id());
        $this->assertTrue(session_get_cookie_params()['httponly']);
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testNoSessionIsStartedWithoutCookieForReads() {
        $probe = new SessionFixationMemberProbe();

        $this->assertNull($probe->read('Member'));
        $this->assertSame(PHP_SESSION_NONE, session_status());
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testMemberLoginRegeneratesSessionId() {
        $old = $this->fixate('Cart|s:3:"abc";');

        $result = $this->process(new Login(), ['username' => 'alice', 'password' => 'Alice123']);

        $this->assertSame(['success' => true], $result);
        $this->assertRegenerated($old);
        $this->assertSame($this->alice['id'], $_SESSION['Member']['id']);
        $this->assertSame('abc', $_SESSION['Cart']);
        $this->assertStringContainsString('Member|', $this->storedSession());
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testFailedMemberLoginKeepsSessionUntouched() {
        $result = $this->process(new Login(), ['username' => 'alice', 'password' => 'wrong']);

        $this->assertSame('error.login-failed', $result['error']);
        $this->assertSame(PHP_SESSION_NONE, session_status());
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testMemberLoginWithoutPriorSessionStartsFreshOne() {
        $result = $this->process(new Login(), ['username' => 'alice', 'password' => 'Alice123']);

        $this->assertSame(['success' => true], $result);
        $this->assertSame(PHP_SESSION_ACTIVE, session_status());
        $this->assertSame($this->alice['id'], $_SESSION['Member']['id']);
        $this->assertTrue(session_get_cookie_params()['httponly']);
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testOAuthLoginRegeneratesSessionId() {
        $old = $this->fixate();

        $probe = new SessionFixationOAuthProbe();
        $result = (function () {
            return $this->login(['username' => 'line_U1234', 'name' => 'Line User', 'disabled' => false]);
        })->call($probe);

        $this->assertTrue($result['success']);
        $this->assertSame('302.php', $result['view']);
        $this->assertRegenerated($old);
        $this->assertSame('line_U1234', $_SESSION['Member']['username']);
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testBackendLoginRegeneratesSessionId() {
        $old = $this->fixate();

        $result = $this->process(require APP_HOME . 'controller/backend/user/login.php', ['username' => 'boss', 'password' => 'Boss1234', 'timestamp' => 'ts1']);

        $this->assertSame(['success' => true], $result);
        $this->assertRegenerated($old);
        $this->assertSame(5000, $_SESSION['User']['id']);
        $this->assertStringContainsString('User|', $this->storedSession());
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testBackendFailedLoginDoesNotStartSession() {
        $result = $this->process(require APP_HOME . 'controller/backend/user/login.php', ['username' => 'boss', 'password' => 'bad', 'timestamp' => 'ts1']);

        $this->assertSame('error.login-failed', $result['error']);
        $this->assertSame(PHP_SESSION_NONE, session_status());
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testChangePasswordRegeneratesSessionId() {
        $old = $this->fixate();

        $probe = new SessionFixationMemberProbe();
        $probe->write('User', model('User')->get(5000));

        $this->assertSame($old, session_id());

        $result = $this->process(require APP_HOME . 'controller/backend/user/change-password.php', ['current' => 'Boss1234', 'password' => 'Boss5678', 'confirm' => 'Boss5678']);

        $this->assertSame(['success' => true], $result);
        $this->assertRegenerated($old);
        $this->assertTrue(password_verify('Boss5678', $_SESSION['User']['password']));
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testBackendLogoutRegeneratesSessionId() {
        define('USER_ID', 5000);

        $old = $this->fixate();

        $probe = new SessionFixationMemberProbe();
        $probe->write('User', model('User')->get(5000));
        $probe->write('Member', model('Member')->get($this->alice['id']));

        $result = $this->process(require APP_HOME . 'controller/backend/user/logout.php');

        $this->assertTrue($result['success']);
        $this->assertRegenerated($old);
        $this->assertArrayNotHasKey('User', $_SESSION);
        $this->assertArrayHasKey('Member', $_SESSION);
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testMemberSwitchRegeneratesSessionId() {
        define('USER_ID', 1);

        $old = $this->fixate();

        $probe = new SessionFixationMemberProbe();
        $probe->write('User', model('User')->get(5000));

        $controller = require APP_HOME . 'controller/backend/member/switch.php';
        $controller->args([$this->alice['id']]);

        $result = $this->process($controller);

        $this->assertTrue($result['success']);
        $this->assertRegenerated($old);
        $this->assertSame($this->alice['id'], $_SESSION['Member']['id']);
        $this->assertSame(1, $_SESSION['Member']['original_user']);
        $this->assertSame(5000, $_SESSION['User']['id']);
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testMemberSwitchToMissingMemberDoesNotRegenerate() {
        define('USER_ID', 1);

        $old = $this->fixate();

        $probe = new SessionFixationMemberProbe();
        $probe->write('User', model('User')->get(5000));

        $controller = require APP_HOME . 'controller/backend/member/switch.php';
        $controller->args([999999999]);

        $this->assertSame(['error' => 'error.data-not-found'], $this->process($controller));
        $this->assertSame($old, session_id());
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testVendorSwitchRegeneratesSessionId() {
        define('USER_ID', 1);

        $old = $this->fixate();

        $probe = new SessionFixationMemberProbe();
        $probe->write('User', model('User')->get(5000));

        $controller = require APP_HOME . 'controller/backend/vendor/switch.php';
        $controller->args([$this->vendor['id']]);

        $result = $this->process($controller);

        $this->assertTrue($result['success']);
        $this->assertRegenerated($old);
        $this->assertSame($this->vendor['id'], $_SESSION['Vendor']['id']);
        $this->assertSame(1, $_SESSION['Vendor']['original_user']);
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testMemberLogoutRegeneratesSessionId() {
        $old = $this->fixate();

        $probe = new SessionFixationMemberProbe();
        $probe->write('Member', model('Member')->get($this->alice['id']));
        $probe->write('User', model('User')->get(5000));

        $result = $this->process(new Logout());

        $this->assertTrue($result['success']);
        $this->assertRegenerated($old);
        $this->assertArrayNotHasKey('Member', $_SESSION);
        $this->assertSame(5000, $_SESSION['User']['id']);
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testMemberRememberMeRecallRegeneratesSessionId() {
        $old = $this->fixate();
        $token = $this->rememberToken('matrix-m', $this->alice);

        $member = (new SessionFixationMemberProbe())->member();

        $this->assertSame($this->alice['id'], $member['id']);
        $this->assertRegenerated($old);
        $this->assertSame($this->alice['id'], $_SESSION['Member']['id']);
        $this->assertFileDoesNotExist(APP_DATA . "matrix-m/{$token}");
        $this->assertCount(1, glob(APP_DATA . 'matrix-m/*'));
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testMemberFromSessionDoesNotRegenerate() {
        $old = $this->fixate();

        $probe = new SessionFixationMemberProbe();
        $probe->write('Member', model('Member')->get($this->alice['id']));

        $member = (new SessionFixationMemberProbe())->member();

        $this->assertSame($this->alice['id'], $member['id']);
        $this->assertSame($old, session_id());
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testVendorRememberMeRecallRegeneratesSessionId() {
        $old = $this->fixate();
        $token = $this->rememberToken('matrix-v', $this->vendor);

        $vendor = (new SessionFixationVendorProbe())->vendor();

        $this->assertSame($this->vendor['id'], $vendor['id']);
        $this->assertRegenerated($old);
        $this->assertSame($this->vendor['id'], $_SESSION['Vendor']['id']);
        $this->assertFileDoesNotExist(APP_DATA . "matrix-v/{$token}");
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testStaleRememberMeTokenDoesNotLogIn() {
        $this->fixate();

        $stale = $this->alice;
        $stale['password'] = password_hash('Old12345', PASSWORD_DEFAULT);

        $this->rememberToken('matrix-m', $stale);

        $this->assertFalse((new SessionFixationMemberProbe())->member());
        $this->assertArrayNotHasKey('Member', $_SESSION ?? []);
    }

    private function rememberToken($folder, $who) {
        $token = bin2hex(random_bytes(32));

        create_folder(APP_DATA . $folder);
        file_put_contents(APP_DATA . "{$folder}/{$token}", json_encode(['id' => $who['id'], 'password' => $who['password']]));

        $_COOKIE[$folder] = $token;

        return $token;
    }

}

class SessionFixationMemberProbe extends Controller {

    use MemberAware;

    public function read($name) {
        return $this->get($name);
    }

    public function write($name, $value) {
        $this->set($name, $value);
    }

}

class SessionFixationVendorProbe extends Controller {

    use VendorAware;

}

class SessionFixationOAuthProbe extends Controller {

    use OAuthLogin;

}
