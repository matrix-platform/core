<?php

namespace Tests\Feature;

use matrix\db\Model;
use matrix\web\Controller;
use matrix\web\MemberController;
use matrix\web\UserController;
use matrix\web\VendorController;
use Tests\Support\DatabaseTestCase;

/**
 * 網頁端的登入守門。守門成功會 define 身分常數，所以每個測試獨立行程。
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class WebControllerAuthTest extends DatabaseTestCase {

    private $user;
    private $member;
    private $vendor;

    protected function setUp(): void {
        parent::setUp();

        Model::enableAdministration();

        $_COOKIE = [];
        $_GET = [];
        $_SERVER['REQUEST_URI'] = '/private/page?x=1';

        $this->user = model('User')->insert(['id' => 5000, 'username' => 'boss', 'password' => 'Boss1234', 'begin_date' => '2020-01-01', 'disabled' => false]);
        $this->member = model('Member')->insert(['username' => 'alice', 'password' => 'Alice123', 'disabled' => false]);
        $this->vendor = model('Vendor')->insert(['username' => 'shop', 'password' => 'Shop1234', 'disabled' => false]);
    }

    private function execute($controller, array $session = []) {
        $controller->session = $session;
        $controller->response()->content('');
        $controller->method('GET')->name('/private')->path('/private');

        ob_start();
        $controller->execute();
        ob_end_clean();

        return $controller->response();
    }

    public function testAnonymousVisitorsAreSentToTheMatchingLoginPage() {
        $target = base64_urlencode('/private/page?x=1');
        $cases = [
            [new WebAuthUser(), APP_ROOT . "backend/login/{$target}"],
            [new WebAuthMember(), APP_ROOT . "login/{$target}"],
            [new WebAuthVendor(), APP_ROOT . "vendor/login-form/{$target}"],
        ];

        foreach ($cases as list($controller, $location)) {
            $response = $this->execute($controller);

            $this->assertSame($location, $response->redirect());
            $this->assertNull($response->status());
            $this->assertFalse($controller->handled);
        }
    }

    public function testAnonymousAjaxGets401() {
        define('AJAX', true);

        foreach ([new WebAuthUser(), new WebAuthMember(), new WebAuthVendor()] as $controller) {
            $response = $this->execute($controller);

            $this->assertSame(401, $response->status());
            $this->assertNull($response->redirect());
            $this->assertFalse($controller->handled);
        }
    }

    public function testUserIsAdmittedWithLevel() {
        $controller = new WebAuthUser();

        $this->execute($controller, ['User' => $this->user]);

        $this->assertTrue($controller->handled);
        $this->assertSame(5000, USER_ID);
        $this->assertSame(3, USER_LEVEL);
    }

    public function testRootUserHasLevelOne() {
        self::pdo()->exec("UPDATE base_user SET password = 'h' WHERE id = 1");

        $this->execute(new WebAuthUser(), ['User' => ['id' => 1, 'password' => 'h']]);

        $this->assertSame(1, USER_LEVEL);
    }

    public function testUserWithChangedPasswordIsSignedOut() {
        $controller = new WebAuthUser();
        $stale = ['id' => 5000, 'password' => 'old-hash'];

        $this->execute($controller, ['User' => $stale]);

        $this->assertFalse($controller->handled);
        $this->assertArrayNotHasKey('User', $controller->session);
    }

    public function testMemberAndVendorAreAdmitted() {
        $member = new WebAuthMember();
        $this->execute($member, ['Member' => $this->member]);

        $vendor = new WebAuthVendor();
        $this->execute($vendor, ['Vendor' => $this->vendor]);

        $this->assertTrue($member->handled);
        $this->assertSame($this->member['id'], MEMBER_ID);
        $this->assertTrue($vendor->handled);
        $this->assertSame($this->vendor['id'], VENDOR_ID);
    }

    public function testDisabledMemberIsSignedOutUnlessImpersonatedByStaff() {
        self::pdo()->exec('UPDATE base_member SET disabled = true');

        $plain = new WebAuthMember();
        $this->execute($plain, ['Member' => $this->member]);

        $this->assertFalse($plain->handled);
        $this->assertArrayNotHasKey('Member', $plain->session);

        $switched = new WebAuthMember();
        $this->execute($switched, ['Member' => ['original_user' => 5000] + $this->member]);

        $this->assertTrue($switched->handled);
        $this->assertSame(5000, $switched->session['Member']['original_user']);
    }

    public function testDisabledVendorIsSignedOut() {
        self::pdo()->exec('UPDATE base_vendor SET disabled = true');

        $controller = new WebAuthVendor();
        $this->execute($controller, ['Vendor' => $this->vendor]);

        $this->assertFalse($controller->handled);
        $this->assertArrayNotHasKey('Vendor', $controller->session);
    }

    public function testUserSettingIsReadFromDataFolder() {
        create_folder(APP_DATA . 'setting');
        file_put_contents(APP_DATA . 'setting/5000', '{"page-size":50}');

        $probe = new WebAuthSetting();

        $probe->session = [];
        $this->assertSame([], $probe->setting());

        $probe = new WebAuthSetting();
        $probe->session = ['User' => $this->user];
        $this->assertSame(['page-size' => 50], $probe->setting());
    }

    public function testDefaultAvailability() {
        $expect = [
            [new Controller(), 'GET', 'POST'],
            [new MemberController(), 'GET', 'POST'],
            [new VendorController(), 'GET', 'POST'],
            [new UserController(), 'POST', 'GET'],
        ];

        foreach ($expect as list($controller, $allowed, $denied)) {
            $controller->name('/a')->path('/a');

            $this->assertTrue($controller->method($allowed)->available(), get_class($controller));
            $this->assertFalse($controller->method($denied)->available(), get_class($controller));
            $this->assertFalse($controller->method($allowed)->path('/a/1')->available(), get_class($controller));
        }
    }

}

trait WebAuthProbe {

    public $session = [];
    public $handled = false;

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

    protected function handle() {
        $this->handled = true;
    }

}

class WebAuthUser extends UserController {

    use WebAuthProbe;

}

class WebAuthMember extends MemberController {

    use WebAuthProbe;

}

class WebAuthVendor extends VendorController {

    use WebAuthProbe;

}

class WebAuthSetting extends UserController {

    use WebAuthProbe;

    public function setting() {
        return $this->loadSetting();
    }

}
