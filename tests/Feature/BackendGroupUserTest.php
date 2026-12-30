<?php

namespace Tests\Feature;

use Tests\Support\BackendTestCase;

/**
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class BackendGroupUserTest extends BackendTestCase {

    private function backups($folder) {
        return glob(APP_DATA . "permission/{$folder}/.*-*");
    }

    public function testGroupInsertSavesPermissionFile() {
        $this->actingAs(1);

        $json = $this->send('/backend/group/insert', ['title' => 'Editors', 'permissions' => ['menu:query', '', 'menu:update', 'page:query']])->json();

        $this->assertSame('Editors', $this->value('SELECT title FROM base_group'));
        $this->assertSame(['menu' => ['query' => 1, 'update' => 1], 'page' => ['query' => 1]], load_data("permission/Group/{$json['data']['id']}"));
    }

    public function testGroupInsertValidationFailureWritesNoFile() {
        $this->actingAs(1);

        $json = $this->send('/backend/group/insert', ['permissions' => ['menu:query']])->json();

        $this->assertSame(['title:required'], $this->errors($json));
        $this->assertSame(0, (int) $this->value('SELECT COUNT(*) FROM base_group'));
        $this->assertDirectoryDoesNotExist(APP_DATA . 'permission/Group');
    }

    public function testGroupUpdateReplacesPermissionsAndKeepsBackup() {
        $this->actingAs(1);
        $group = $this->seed('Group', ['title' => 'Editors']);
        $this->writePermission("Group/{$group['id']}", ['menu:delete']);

        $this->send("/backend/group/update/{$group['id']}", ['title' => 'Editors', 'permissions' => ['menu:query']]);

        $this->assertSame(['menu' => ['query' => 1]], load_data("permission/Group/{$group['id']}"));

        $backups = $this->backups('Group');

        $this->assertCount(1, $backups);
        $this->assertSame(['menu' => ['delete' => 1]], json_decode(file_get_contents($backups[0]), true));
    }

    public function testGroupUpdateWithoutPermissionFieldKeepsThem() {
        $this->actingAs(1);
        $group = $this->seed('Group', ['title' => 'Editors']);
        $this->writePermission("Group/{$group['id']}", ['menu:delete']);

        $this->send("/backend/group/update/{$group['id']}", ['title' => 'Renamed']);

        $this->assertSame('Renamed', $this->value('SELECT title FROM base_group'));
        $this->assertSame(['menu' => ['delete' => 1]], load_data("permission/Group/{$group['id']}"));
    }

    public function testGroupContentIncludesPermissions() {
        $this->actingAs(1);
        $group = $this->seed('Group', ['title' => 'Editors']);
        $this->writePermission("Group/{$group['id']}", ['menu:query']);

        $data = $this->send("/backend/group/{$group['id']}")->json()['data'];

        $this->assertSame(['menu' => ['query' => 1]], $data['permissions']);
    }

    public function testGroupDeleteRevokesPermissions() {
        $this->actingAs(1);
        $group = $this->seed('Group', ['title' => 'Editors']);
        $this->writePermission("Group/{$group['id']}", ['menu:query']);

        $this->send("/backend/group/delete/{$group['id']}", ['confirm' => '1']);

        $this->assertSame(0, (int) $this->value('SELECT COUNT(*) FROM base_group'));
        $this->assertSame([], load_data("permission/Group/{$group['id']}"));
        $this->assertCount(1, $this->backups('Group'));
    }

    public function testPermissionTreeOffersNoSystemOrUserTags() {
        $this->actingAs(1);
        $controller = $this->route('/backend/group/new');

        define('USER_ID', 1);

        $styles = $controller->remix([]);
        $nodes = $styles[0]['column']['options'];
        $members = $nodes['members']['nodes']['member'];

        $this->assertSame('checkbox-tree', $styles[0]['type']);
        $this->assertSame('permissions', $styles[0]['name']);
        // member/delete、insert、new 是 system 標籤，不提供勾選
        $this->assertSame(['query' => 'query', 'update' => 'update', 'switch' => 'switch'], $members['tags']);
    }

    public function grantableMenus() {
        return [[null], ['group|website']];
    }

    /**
     * @dataProvider grantableMenus
     */
    public function testGrantablePermissionsMatchThePermissionTree($excludes) {
        set_cfg('backend.exclude-menu-nodes', $excludes);
        $this->actingAs(self::STAFF);
        $controller = $this->route('/backend/group/new');

        define('USER_ID', self::STAFF);

        $offered = [];
        $collect = function ($nodes) use (&$collect, &$offered) {
            foreach ($nodes as $path => $node) {
                if (!empty($node['tags'])) {
                    $offered[$path] = $node['tags'];
                }

                $collect($node['nodes'] ?? []);
            }
        };
        $collect($controller->remix([])[0]['column']['options']);

        $this->assertNotEmpty($offered);
        $this->assertEquals($offered, $controller->grantable());
        $this->assertSame($excludes === null, isset($offered['group']));
    }

    public function testUserInsertCreatesStaffAccountWithPermissions() {
        $this->actingAs(1);

        $json = $this->send('/backend/user/insert', ['username' => 'eve', 'password' => 'Eve12345', 'begin_date' => '2020-01-01', 'disabled' => 'false', 'permissions' => ['member:query']])->json();

        $row = $this->row("SELECT * FROM base_user WHERE username = 'eve'");

        $this->assertGreaterThan(1000, (int) $row['id']);
        $this->assertTrue(password_verify('Eve12345', $row['password']));
        $this->assertSame(['member' => ['query' => 1]], load_data("permission/User/{$json['data']['id']}"));
    }

    public function testPasswordMustBeText() {
        $this->actingAs(1);

        $json = $this->send('/backend/user/insert', ['username' => 'eve', 'password' => ['Eve12345'], 'begin_date' => '2020-01-01', 'disabled' => 'false'])->json();

        $this->assertSame(['password:string'], $this->errors($json));
        $this->assertSame(0, (int) $this->value("SELECT COUNT(*) FROM base_user WHERE username = 'eve'"));
    }

    public function testWeakPasswordIsRejectedWhenCreatingAccounts() {
        $this->actingAs(1);

        $json = $this->send('/backend/user/insert', ['username' => 'eve', 'password' => '1', 'begin_date' => '2020-01-01', 'disabled' => 'false'])->json();

        $this->assertSame([['name' => 'password', 'message' => i18n('error.invalid-password')]], $json);
        $this->assertSame(0, (int) $this->value("SELECT COUNT(*) FROM base_user WHERE username = 'eve'"));
    }

    public function testWeakPasswordIsRejectedWhenResettingAccounts() {
        $this->actingAs(1);
        $this->exec("INSERT INTO base_user (id, username, password, begin_date, disabled) VALUES (6000, 'temp', 'old-hash', '2020-01-01', FALSE)");

        $json = $this->send('/backend/user/update/6000', ['username' => 'temp', 'password' => 'abcdef', 'begin_date' => '2020-01-01', 'disabled' => 'false'])->json();

        $this->assertSame([['name' => 'password', 'message' => i18n('error.invalid-password')]], $json);
        $this->assertSame('old-hash', $this->value('SELECT password FROM base_user WHERE id = 6000'));
    }

    public function testAccountCanBeUpdatedWithoutChangingThePassword() {
        $this->actingAs(1);
        $this->exec("INSERT INTO base_user (id, username, password, begin_date, disabled) VALUES (6000, 'temp', 'old-hash', '2020-01-01', FALSE)");

        $json = $this->send('/backend/user/update/6000', ['username' => 'renamed', 'begin_date' => '2020-01-01', 'disabled' => 'false'])->json();

        $this->assertTrue($json['success']);
        $this->assertSame(['username' => 'renamed', 'password' => 'old-hash'], $this->row('SELECT username, password FROM base_user WHERE id = 6000'));
    }

    public function testPasswordRuleIsConfigurable() {
        $this->actingAs(1);
        $form = ['username' => 'eve', 'password' => '123456', 'begin_date' => '2020-01-01', 'disabled' => 'false'];

        set_cfg('backend.password-pattern', '/^\d{8}$/D');
        $this->assertSame(['password'], array_column($this->send('/backend/user/insert', $form)->json(), 'name'));

        set_cfg('backend.password-pattern', null);
        $this->assertTrue($this->send('/backend/user/insert', $form)->json()['success']);
    }

    public function testUserDeleteRevokesPermissions() {
        $this->actingAs(1);
        $this->exec("INSERT INTO base_user (id, username, begin_date, disabled) VALUES (6000, 'temp', '2020-01-01', FALSE)");
        $this->writePermission('User/6000', ['member:query']);

        $this->send('/backend/user/delete/6000', ['confirm' => '1']);

        $this->assertSame([], load_data('permission/User/6000'));
        $this->assertSame(2, (int) $this->value('SELECT COUNT(*) FROM base_user'));
    }

    /**
     * @dataProvider protectedWrites
     */
    public function testBuiltInAccountsCannotBeTamperedWith($actor, $path, array $form) {
        $this->actingAs($actor, ['user:update', 'user:delete']);
        $before = $this->exec('SELECT * FROM base_user WHERE id <= 2 ORDER BY id')->fetchAll();

        $json = $this->send($path, $form)->json();

        $this->assertSame('error.permission-denied', $json['error']);
        $this->assertSame($before, $this->exec('SELECT * FROM base_user WHERE id <= 2 ORDER BY id')->fetchAll());
    }

    public function protectedWrites() {
        $takeover = ['username' => 'hijacked', 'password' => 'Hijack12', 'disabled' => 'false'];

        return [
            'admin updates root' => [2, '/backend/user/update/1', $takeover],
            'staff updates root' => [5000, '/backend/user/update/1', $takeover],
            'staff updates admin' => [5000, '/backend/user/update/2', ['username' => 'admin', 'password' => 'Hijack12', 'disabled' => 'false']],
            'root deletes root' => [1, '/backend/user/delete/1', ['confirm' => '1']],
            'admin deletes admin' => [2, '/backend/user/delete/2', ['confirm' => '1']],
        ];
    }

    public function testUserContentHidesPasswordAndShowsPermissions() {
        $this->actingAs(1);
        $this->exec("INSERT INTO base_user (id, username, password, begin_date, disabled) VALUES (6000, 'temp', 'stored-hash', '2020-01-01', FALSE)");
        $this->writePermission('User/6000', ['member:query']);

        $data = $this->send('/backend/user/6000')->json()['data'];

        $this->assertArrayNotHasKey('password', $data);
        $this->assertSame(['member' => ['query' => 1]], $data['permissions']);
    }

    public function testRootAccountContentIsHiddenFromOthers() {
        $this->actingAs(2);

        $json = $this->send('/backend/user/1')->json();

        $this->assertSame('error.data-not-found', $json['error']);
        $this->assertArrayNotHasKey('data', $json);
    }

    public function testRootAccountContentIsVisibleToRoot() {
        $this->actingAs(1);

        $this->assertSame('root@matrix', $this->send('/backend/user/1')->json()['data']['username']);
    }

    public function testRootUserLogContentIsVisibleToRoot() {
        $this->actingAs(1);
        $log = $this->seed('UserLog', ['user_id' => 1, 'type' => 1]);

        $this->assertSame('root@matrix', $this->send("/backend/user-log/{$log['id']}")->json()['data']['username']);
    }

    public function testRootUserLogContentIsHiddenFromOthers() {
        $this->actingAs(2);
        $log = $this->seed('UserLog', ['user_id' => 1, 'type' => 1]);

        // 這條路徑改用 error.php，CLI 下直接印出訊息而不寫 JSON
        $this->send("/backend/user-log/{$log['id']}");

        $this->assertSame(i18n('error.data-not-found'), $this->output);
    }

    public function testUserLogListExcludesRootForOthers() {
        $this->actingAs(2);
        $this->seed('UserLog', ['user_id' => 1, 'type' => 1]);
        $this->seed('UserLog', ['user_id' => 2, 'type' => 1]);

        $json = $this->send('/backend/user-log')->json();

        $this->assertSame([2], array_column($json['data'], 'user_id'));
    }

}
