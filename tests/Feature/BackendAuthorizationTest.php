<?php

namespace Tests\Feature;

use matrix\web\backend\DeleteController;
use matrix\web\backend\UpdateController;
use Tests\Support\BackendTestCase;

/**
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class BackendAuthorizationTest extends BackendTestCase {

    public function testAnonymousAjaxRequestGets401AndWritesNothing() {
        define('AJAX', true);

        $member = $this->seedMember();

        $response = $this->send("/backend/member/update/{$member['id']}", ['name' => 'Mallory']);

        $this->assertSame(401, $response->status());
        $this->assertSame('Alice', $this->value('SELECT name FROM base_member'));
    }

    public function testAnonymousPageRequestIsRedirectedToLogin() {
        $member = $this->seedMember();

        $response = $this->send("/backend/member/{$member['id']}");

        $this->assertNull($response->json());
        $this->assertSame(APP_ROOT . 'backend/login/' . base64_urlencode('/backend/test'), $response->redirect());
    }

    /**
     * @dataProvider disabledAccounts
     */
    public function testSessionOfInvalidatedAccountIsRejected($column, $value) {
        define('AJAX', true);

        $this->actingAs(self::STAFF, ['member:update']);
        $this->exec("UPDATE base_user SET {$column} = ? WHERE id = ?", [$value, self::STAFF]);
        $member = $this->seedMember();

        $response = $this->send("/backend/member/update/{$member['id']}", ['name' => 'Mallory']);

        $this->assertSame(401, $response->status());
        $this->assertArrayNotHasKey('User', $_SESSION);
        $this->assertSame('Alice', $this->value('SELECT name FROM base_member'));
    }

    public function disabledAccounts() {
        return [
            'disabled' => ['disabled', true],
            'expired' => ['expire_date', '2020-01-02'],
            'not started' => ['begin_date', '2999-01-01'],
            'password changed elsewhere' => ['password', 'other-hash'],
        ];
    }

    /**
     * @dataProvider writePaths
     */
    public function testStaffWithoutPermissionGets403AndNothingChanges($path, array $form) {
        $this->actingAs(self::STAFF, ['member:query']);
        $this->seedMember(['id' => 7000]);

        $response = $this->send($path, $form);

        $this->assertSame(403, $response->status());
        $this->assertNull($response->json());
        $this->assertSame(1, (int) $this->value('SELECT COUNT(*) FROM base_member'));
        $this->assertSame('Alice', $this->value('SELECT name FROM base_member'));
    }

    public function writePaths() {
        return [
            'insert' => ['/backend/member/insert', ['username' => 'eve', 'disabled' => 'false']],
            'update' => ['/backend/member/update/7000', ['name' => 'Mallory']],
            'delete' => ['/backend/member/delete/7000', ['confirm' => '1']],
            'switch' => ['/backend/member/switch/7000', []],
            'user insert' => ['/backend/user/insert', ['username' => 'eve', 'disabled' => 'false']],
            'group insert' => ['/backend/group/insert', ['title' => 'G']],
        ];
    }

    public function testUserPermissionAllowsOnlyTheGrantedAction() {
        $this->actingAs(self::STAFF, ['member:update']);
        $member = $this->seedMember(['id' => 7000]);

        $update = $this->send('/backend/member/update/7000', ['username' => 'alice', 'name' => 'Renamed', 'disabled' => 'false']);

        $this->assertTrue($update->json()['success']);
        $this->assertSame('Renamed', $this->value('SELECT name FROM base_member'));

        $delete = $this->send('/backend/member/delete/7000', ['confirm' => '1']);

        $this->assertSame(403, $delete->status());
        $this->assertSame(1, (int) $this->value('SELECT COUNT(*) FROM base_member'));
    }

    public function testGroupPermissionIsInherited() {
        $this->writePermission('Group/10', ['member:update']);
        $this->actingAs(self::STAFF, [], 10);

        $this->assertNotFalse($this->authorized()->permitted('member/update'));
        $this->assertFalse($this->authorized()->permitted('member/delete'));
    }

    public function testUserAndGroupPermissionsAreMerged() {
        $this->writePermission('Group/10', ['member:update']);
        $this->actingAs(self::STAFF, ['group:delete'], 10);

        $controller = $this->authorized();

        $this->assertNotFalse($controller->permitted('member/update'));
        $this->assertNotFalse($controller->permitted('group/delete'));
        $this->assertFalse($controller->permitted('group/update'));
    }

    public function testAdminMayUseOrdinaryButNotSystemActions() {
        $this->actingAs(2);
        $this->seedMember(['id' => 7000]);

        $response = $this->send('/backend/member/delete/7000', ['confirm' => '1']);

        $this->assertSame(403, $response->status());
        $this->assertSame(1, (int) $this->value('SELECT COUNT(*) FROM base_member'));

        $update = $this->send('/backend/member/update/7000', ['username' => 'alice', 'name' => 'ByAdmin', 'disabled' => 'false']);

        $this->assertTrue($update->json()['success']);
        $this->assertSame('ByAdmin', $this->value('SELECT name FROM base_member'));
    }

    public function testRootMayUseSystemActions() {
        $this->actingAs(1);
        $this->seedMember(['id' => 7000]);

        $response = $this->send('/backend/member/delete/7000', ['confirm' => '1']);

        $this->assertTrue($response->json()['success']);
        $this->assertSame(0, (int) $this->value('SELECT COUNT(*) FROM base_member'));
    }

    public function testExcludedMenuNodeIsDetachedForAdmin() {
        set_cfg('backend.exclude-menu-nodes', 'member|no-such-node');
        $this->actingAs(2);

        $menus = $this->authorized()->menus();

        $this->assertNull($menus['member']['parent']);
        $this->assertArrayNotHasKey('ranking', $menus['member']);
        $this->assertArrayNotHasKey('no-such-node', $menus);
    }

    public function testExcludedMenuNodeStaysForRoot() {
        set_cfg('backend.exclude-menu-nodes', 'member');
        $this->actingAs(1);

        $menus = $this->authorized()->menus();

        $this->assertSame('members', $menus['member']['parent']);
        $this->assertSame(1000, $menus['member']['ranking']);
    }

    public function testBackendIndexShowsOnlyPermittedNodes() {
        $this->actingAs(self::STAFF, ['member:query']);

        $nodes = $this->send('/backend', [], 'GET')->json()['nodes'];

        $this->assertArrayHasKey('members', $nodes);
        $this->assertSame(['member'], array_keys($nodes['members']['nodes']));
        $this->assertArrayNotHasKey('website', $nodes);
        $this->assertArrayNotHasKey('vendors', $nodes);
        $this->assertArrayNotHasKey('system', $nodes);
    }

    public function testWriteRouteRequiresCsrfToken() {
        $_SERVER['HTTP_MATRIX_TOKEN'] = 'forged';

        $this->assertNull($this->route('/backend/member/update/7000'));
    }

    /**
     * @dataProvider unroutable
     */
    public function testWriteControllersRejectOtherMethodsAndMalformedPaths($path, $method, $controllerClass) {
        $this->assertNotInstanceOf($controllerClass, $this->route($path, $method));
    }

    public function unroutable() {
        return [
            'GET update' => ['/backend/member/update/7000', 'GET', UpdateController::class],
            'GET delete' => ['/backend/member/delete/7000', 'GET', DeleteController::class],
            'update without id' => ['/backend/member/update', 'POST', UpdateController::class],
            'update with extra segment' => ['/backend/member/update/7000/1', 'POST', UpdateController::class],
        ];
    }

    public function testDeploymentUpdateChecksTargetUpdatePermission() {
        $this->actingAs(self::STAFF, ['menu:query']);
        $first = $this->seed('Menu', ['title' => 'first', 'ranking' => 100]);
        $second = $this->seed('Menu', ['title' => 'second', 'ranking' => 200]);

        $response = $this->send('/backend/deployment/update/' . base64_urlencode('menu'), ['id' => [$second['id'], $first['id']]]);

        $this->assertSame(403, $response->status());
        $this->assertSame(100, (int) $this->value("SELECT ranking FROM base_menu WHERE title = 'first'"));
    }

    public function testDeploymentContentRequiresTargetQueryPermission() {
        set_cfg('backend.deployment-modal', 'raw.php');
        $this->actingAs(self::STAFF);
        $this->seedMember();

        $response = $this->send('/backend/deployment/' . base64_urlencode('member'));

        $this->assertArrayNotHasKey('data', $response->json() ?: []);
    }

    public function testDeploymentContentIsAvailableWithTargetQueryPermission() {
        set_cfg('backend.deployment-modal', 'raw.php');
        $this->actingAs(self::STAFF, ['member:query']);
        $this->seedMember();

        $response = $this->send('/backend/deployment/' . base64_urlencode('member'));

        $this->assertSame(['alice'], array_column($response->json()['data'], 'title'));
    }

    public function testInsertIgnoresClientSuppliedId() {
        $this->actingAs(self::STAFF, ['user:insert']);

        $response = $this->send('/backend/user/insert', ['id' => '500', 'username' => 'eve', 'password' => 'Eve12345', 'disabled' => 'false']);

        $this->assertTrue($response->json()['success']);
        $this->assertGreaterThan(1000, (int) $this->value("SELECT id FROM base_user WHERE username = 'eve'"));
    }

    public function testStaffCannotGrantSystemPermissionToSelf() {
        $this->actingAs(self::STAFF, ['user:update']);

        $this->send('/backend/user/update/' . self::STAFF, ['username' => 'staff5000', 'disabled' => 'false', 'permissions' => ['user:update', 'member:system']]);

        $this->assertSame(['user' => ['update' => 1]], load_data('permission/User/' . self::STAFF));
    }

    private function authorized() {
        $controller = $this->route('/backend/member/insert');
        $id = (int) $_SESSION['User']['id'];

        defined('USER_ID') || define('USER_ID', $id);
        defined('USER_LEVEL') || define('USER_LEVEL', $id > 1000 ? 3 : ($id > 1 ? 2 : 1));

        return $controller;
    }

}
