<?php

namespace Tests\Feature;

use Tests\Support\BackendTestCase;

/**
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class BackendActionTest extends BackendTestCase {

    private function menu($title, array $data = []) {
        return $this->seed('Menu', $data + ['title' => $title]);
    }

    private function rankings() {
        return $this->exec('SELECT title FROM base_menu ORDER BY ranking')->fetchAll(\PDO::FETCH_COLUMN);
    }

    private function sort(array $ids) {
        return $this->send('/backend/deployment/update/' . base64_urlencode('menu'), ['id' => $ids]);
    }

    public function testDeploymentUpdateReordersRows() {
        $this->actingAs(1);
        $a = $this->menu('a', ['ranking' => 100]);
        $b = $this->menu('b', ['ranking' => 200]);
        $c = $this->menu('c', ['ranking' => 300]);

        // 成功時走 save-success.php，回應裡沒有 success 欄位
        $this->assertSame('backward', $this->sort([$c['id'], $a['id'], $b['id']])->json()['type']);
        $this->assertSame(['c', 'a', 'b'], $this->rankings());
        $this->assertSame('100,200,300', $this->value("SELECT string_agg(ranking::text, ',' ORDER BY ranking) FROM base_menu"));
    }

    public function testDeploymentUpdateRepairsDuplicatedRankings() {
        $this->actingAs(1);
        $a = $this->menu('a', ['ranking' => 100]);
        $b = $this->menu('b', ['ranking' => 100]);

        $this->sort([$b['id'], $a['id']]);

        $this->assertSame(['b', 'a'], $this->rankings());
        $this->assertSame(2, (int) $this->value('SELECT COUNT(DISTINCT ranking) FROM base_menu'));
    }

    /**
     * @dataProvider brokenOrders
     */
    public function testDeploymentUpdateRejectsListNotMatchingRows(array $offsets, $error) {
        $this->actingAs(1);
        $ids = [$this->menu('a', ['ranking' => 100])['id'], $this->menu('b', ['ranking' => 200])['id']];

        $json = $this->sort(array_map(function ($offset) use ($ids) {
            return $offset === null ? 999 : $ids[$offset];
        }, $offsets))->json();

        $this->assertSame($error, $json['error']);
        $this->assertSame(['a', 'b'], $this->rankings());
    }

    public function brokenOrders() {
        return [
            'empty' => [[], 'error.data-not-found'],
            'missing row' => [[1], 'error.update-failed'],
            'unknown id' => [[null, 0], 'error.update-failed'],
        ];
    }

    public function testDeploymentUpdateRejectsDuplicatedIds() {
        $this->actingAs(1);
        $a = $this->menu('a', ['ranking' => 100]);
        $b = $this->menu('b', ['ranking' => 200]);
        $this->menu('c', ['ranking' => 300]);

        $json = $this->sort([$b['id'], $b['id'], $a['id']])->json();

        $this->assertSame('error.update-failed', $json['error'] ?? null);
        $this->assertSame(['a', 'b', 'c'], $this->rankings());
    }

    private function setVisible($id, $value) {
        return $this->send('/backend/set-visible', ['id' => $id, 'value' => $value]);
    }

    public function testSetVisibleTogglesScheduleColumns() {
        $this->actingAs(1);
        $menu = $this->menu('a');

        $this->assertTrue($this->setVisible("visible:menu/{$menu['id']}", 'false')->json()['success']);

        $row = $this->row('SELECT * FROM base_menu');

        $this->assertNull($row['enable_time']);
        $this->assertNotNull($row['disable_time']);

        $this->setVisible("visible:menu/{$menu['id']}", 'true');

        $row = $this->row('SELECT * FROM base_menu');

        $this->assertNotNull($row['enable_time']);
        $this->assertNull($row['disable_time']);
    }

    public function testSetVisibleNeedsUpdatePermissionOfTarget() {
        $this->actingAs(self::STAFF, ['menu:query']);
        $menu = $this->menu('a');

        $response = $this->setVisible("visible:menu/{$menu['id']}", 'false');

        $this->assertSame(403, $response->status());
        $this->assertNull($this->value('SELECT disable_time FROM base_menu'));
    }

    public function testSetVisibleOnTableWithoutScheduleIsForbidden() {
        $this->actingAs(1);
        $member = $this->seedMember();

        $this->assertSame(403, $this->setVisible("visible:member/{$member['id']}", 'true')->status());
        $this->assertSame(0, (int) $this->value('SELECT COUNT(*) FROM base_manipulation_log WHERE type = 2'));
    }

    public function testSetVisibleUnknownTarget() {
        $this->actingAs(1);

        $this->assertSame(404, $this->setVisible('visible:nothing/1', 'true')->status());
        $this->assertSame('error.data-not-found', $this->setVisible('visible:menu/999', 'true')->json()['error']);
    }

    /**
     * @dataProvider switchTargets
     */
    public function testSwitchAccountLogsInAndRecordsWho($model, $path, $sessionKey, $type) {
        $this->actingAs(1);
        $account = $this->seed($model, ['username' => 'target', 'password' => 'Target12', 'disabled' => false]);

        $json = $this->send("/backend/{$path}/switch/{$account['id']}")->json();

        $this->assertTrue($json['success']);
        $this->assertSame($account['id'], $_SESSION[$sessionKey]['id']);
        $this->assertSame(1, $_SESSION[$sessionKey]['original_user']);

        $log = $this->row('SELECT * FROM base_user_log');

        $this->assertSame($type, (int) $log['type']);
        $this->assertSame(['id' => $account['id'], 'username' => 'target'], json_decode($log['content'], true));
    }

    public function switchTargets() {
        return [
            'member' => ['Member', 'member', 'Member', 5],
            'vendor' => ['Vendor', 'vendor', 'Vendor', 6],
        ];
    }

    public function testSwitchToMissingMember() {
        $this->actingAs(1);

        $this->assertSame('error.data-not-found', $this->send('/backend/member/switch/999')->json()['error']);
        $this->assertArrayNotHasKey('Member', $_SESSION);
    }

    public function testResendUnknownMail() {
        $this->actingAs(1);

        $this->assertSame('error.data-not-found', $this->send('/backend/mail-log/resend/999')->json()['error']);
    }

    public function testChangePasswordStoresNewHashAndLogs() {
        $this->actingAs(1);

        $this->exec('UPDATE base_user SET password = ? WHERE id = 1', [password_hash('Current1', PASSWORD_DEFAULT)]);
        $_SESSION['User'] = $this->row('SELECT * FROM base_user WHERE id = 1');

        $json = $this->send('/backend/user/change-password', ['current' => 'Current1', 'password' => 'Changed1', 'confirm' => 'Changed1'])->json();

        $hash = $this->value('SELECT password FROM base_user WHERE id = 1');

        $this->assertTrue($json['success']);
        $this->assertTrue(password_verify('Changed1', $hash));
        $this->assertSame($hash, $_SESSION['User']['password']);
        $this->assertSame(3, (int) $this->value('SELECT type FROM base_user_log'));
    }

    /**
     * @dataProvider badPasswordForms
     */
    public function testChangePasswordRejections(array $form, array $fields) {
        $this->actingAs(1);

        $hash = password_hash('Current1', PASSWORD_DEFAULT);

        $this->exec('UPDATE base_user SET password = ? WHERE id = 1', [$hash]);
        $_SESSION['User'] = $this->row('SELECT * FROM base_user WHERE id = 1');

        $json = $this->send('/backend/user/change-password', $form)->json();

        $this->assertSame($fields, array_column($json, 'name'));
        $this->assertSame($hash, $this->value('SELECT password FROM base_user WHERE id = 1'));
    }

    public function badPasswordForms() {
        return [
            'empty' => [[], ['current', 'password', 'confirm']],
            'wrong current' => [['current' => 'nope', 'password' => 'Changed1', 'confirm' => 'Changed1'], ['current']],
            'array' => [['current' => 'Current1', 'password' => ['Changed1'], 'confirm' => ['Changed1']], ['password']],
            'mismatch' => [['current' => 'Current1', 'password' => 'Changed1', 'confirm' => 'Changed2'], ['confirm']],
            'too short' => [['current' => 'Current1', 'password' => 'a1', 'confirm' => 'a1'], ['password']],
            'no digit' => [['current' => 'Current1', 'password' => 'abcdefgh', 'confirm' => 'abcdefgh'], ['password']],
        ];
    }

    public function testLogoutClearsSessionAndLogs() {
        $this->actingAs(2);

        $this->send('/backend/user/logout');

        $this->assertArrayNotHasKey('User', $_SESSION);
        $this->assertSame(['user_id' => 2, 'type' => 2], $this->row('SELECT user_id, type FROM base_user_log'));
    }

    public function testChangePageSizeAcceptsOnlyOfferedSizes() {
        $this->actingAs(1);
        $file = APP_DATA . 'setting/1';

        $this->send('/backend/user/change-page-size', ['s' => '50']);

        $this->assertSame(['pageSize' => 50], json_decode(file_get_contents($file), true));

        $this->send('/backend/user/change-page-size', ['s' => '100000']);

        $this->assertFileDoesNotExist($file);
    }

    public function testListUsesSavedPageSize() {
        $this->actingAs(1);

        for ($i = 0; $i < 25; $i++) {
            $this->menu("m{$i}");
        }

        $this->send('/backend/user/change-page-size', ['s' => '20']);

        $json = $this->send('/backend/menu', ['p' => '2'])->json();

        $this->assertSame(20, $json['size']);
        $this->assertCount(5, $json['data']);
    }

    public function testLabelUpdateStoresOverrideAndRemovesIt() {
        $this->actingAs(1);
        $file = APP_DATA . 'i18n/' . LANGUAGE . '/label';

        $this->send('/backend/label/update', ['name' => 'label.title', 'content' => '自訂']);

        $this->assertSame(['title' => '自訂'], json_decode(file_get_contents($file), true));

        $this->send('/backend/label/update', ['name' => 'label.title']);

        $this->assertSame([], json_decode(file_get_contents($file), true));
        $this->assertCount(1, glob(APP_DATA . 'i18n/' . LANGUAGE . '/.label-*'));
    }

    public function testBundleUpdateStoresOnlyDifferences() {
        $this->actingAs(1);
        $default = union_resource('i18n/' . LANGUAGE . '/unit.php');

        $json = $this->send('/backend/i18n/base/update/unit', ['px' => 'Yep', 'rem' => $default['rem']])->json();

        $this->assertSame(['px' => 'Yep'], $json['diff']);
        $this->assertSame(['px' => 'Yep'], load_data('i18n/' . LANGUAGE . '/unit'));

        $data = $this->send('/backend/i18n/base/unit')->json();

        $this->assertSame('Yep', $data['data']['px']);
        $this->assertSame($default['px'], $data['default']['px']);
    }

    public function testBundleAllowListRestrictsNonRoot() {
        set_cfg('backend.i18n/base', 'common');
        $this->actingAs(2);

        $list = $this->send('/backend/i18n/base')->json();

        $this->assertSame(['common'], array_column($list['data'], 'id'));

        $get = $this->send('/backend/i18n/base/unit')->json();

        $this->assertSame('error.data-not-found', $get['error']);

        $update = $this->send('/backend/i18n/base/update/unit', ['px' => 'Yep'])->json();

        $this->assertSame('error.data-not-found', $update['error']);
        $this->assertSame([], load_data('i18n/' . LANGUAGE . '/unit'));
    }

    public function testBundleAllowListPermitsListedFile() {
        set_cfg('backend.i18n/base', 'unit');
        $this->actingAs(2);

        $json = $this->send('/backend/i18n/base/update/unit', ['px' => 'Yep'])->json();

        $this->assertTrue($json['success']);
        $this->assertSame(['px' => 'Yep'], load_data('i18n/' . LANGUAGE . '/unit'));
    }

    public function testBundleUpdateNeedsPermission() {
        $this->actingAs(self::STAFF, ['i18n/base:query']);

        $response = $this->send('/backend/i18n/base/update/unit', ['px' => 'Yep']);

        $this->assertSame(403, $response->status());
        $this->assertSame([], load_data('i18n/' . LANGUAGE . '/unit'));
    }

    public function testCustomBundleUpdateAndRead() {
        $this->actingAs(1);

        $this->send('/backend/website-info/update', ['title' => '測試站']);

        $this->assertSame(['title' => '測試站'], load_data('i18n/' . LANGUAGE . '/website-info'));
        $this->assertSame('測試站', $this->send('/backend/website-info')->json()['data']['title']);
    }

    public function testSearchControllerMatchesKeywordAndTitlesRows() {
        $this->actingAs(1);
        $this->seedMember();
        $this->seedMember(['username' => 'bob', 'name' => 'Bob', 'mobile' => '0922222222']);

        $controller = new \matrix\web\backend\SearchController('Member');
        $controller->columns(['username', 'name']);

        $result = (function () {
            return $this->process(['keyword' => 'ALI']);
        })->call($controller);

        $this->assertSame(['alice'], array_column($result['data'], '.title'));
    }

    public function lockedLabels() {
        return [
            '信件樣板' => ['template/sms-warning.to'],
            '不在清單內的語系檔' => ['company.name'],
            '名稱相近的語系檔' => ['backend-locale.fileCount'],
            '沒有語系檔名稱' => ['.x'],
            '沒有項目名稱' => ['backend.'],
            '沒有分隔' => ['backend'],
            '往上層' => ['menu/../template/sms-warning.to'],
            '絕對路徑' => ['/etc/passwd.x'],
            '夾帶引號' => ["backend.x'] a"],
            '換行' => ["backend.x\ny"],
            '不是文字' => [['backend.x']],
            '空值' => [null],
        ];
    }

    /**
     * @dataProvider lockedLabels
     */
    public function testLabelsOutsideTheListCannotBeOpenedOrChanged($name) {
        $this->actingAs(1);
        $folder = create_folder(APP_DATA . 'i18n/' . LANGUAGE);
        file_put_contents("{$folder}/unit", '{"px":"保留"}');
        set_cfg('backend.label', 'raw.php');

        foreach (['label' => [], 'label/update' => ['content' => 'evil@evil.example']] as $path => $form) {
            $json = $this->send("/backend/{$path}", ['name' => $name] + $form)->json();

            $this->assertSame('error.label-not-editable', $json['error'] ?? null, $path);
        }

        $this->assertSame(['unit'], array_values(array_diff(scandir($folder), ['.', '..'])));
        $this->assertSame(['.', '..', LANGUAGE], scandir(dirname($folder)));
    }

    public function testSitesCanAddAndRemoveEditableLabels() {
        $this->actingAs(1);
        set_cfg('backend.label-bundles', ['company' => true, 'page/' => true, 'unit' => false] + cfg('backend.label-bundles'));

        foreach (['company.name' => true, 'page/home.title' => true, 'page.title' => false, 'unit.px' => false] as $name => $allowed) {
            $json = $this->send('/backend/label/update', ['name' => $name, 'content' => 'x'])->json();

            $this->assertSame($allowed, isset($json['success']), $name);
        }
    }

    public function testMenuAndRemarkLabelsAreEditable() {
        $this->actingAs(1);

        foreach (['menu/common.user/new', 'table/User.username.remark', 'options/list-group.0', 'cfg/base.system.debug', 'backend.search'] as $name) {
            $json = $this->send('/backend/label/update', ['name' => $name, 'content' => '自訂'])->json();
            list($bundle, $key) = explode('.', $name, 2);

            $this->assertTrue($json['success'], $name);
            $this->assertSame('自訂', load_data('i18n/' . LANGUAGE . "/{$bundle}")[$key], $name);
        }
    }

    public function testLabelContentMustBeText() {
        $this->actingAs(1);

        $json = $this->send('/backend/label/update', ['name' => 'label.title', 'content' => ['x']])->json();

        $this->assertSame('error.update-failed', $json['error']);
        $this->assertFileDoesNotExist(APP_DATA . 'i18n/' . LANGUAGE . '/label');
    }

    public function labelContents() {
        return [
            '文字原樣保存' => ['A & B < C > D "E"', 'A & B < C > D "E"'],
            'Twig 語法原樣保存' => ['共 {{ count }} 筆{% if max > 1 %}，第 {{ page|raw }} 頁{% endif %}', '共 {{ count }} 筆{% if max > 1 %}，第 {{ page|raw }} 頁{% endif %}'],
            '安全的 HTML' => ['<b>粗體</b> <a href="https://example.test/">連結</a>', '<b>粗體</b> <a href="https://example.test/">連結</a>'],
            '樣式與圖片' => ['<img src="/img/logo.png" alt="" style="margin-bottom:28px;max-width:100%;">', '<img src="/img/logo.png" alt="" style="margin-bottom:28px;max-width:100%;" />'],
            'HTML 內的 Twig 語法' => ['<b>{% if max > 1 %}第 {{ page }} 頁{% endif %}</b>', '<b>{% if max > 1 %}第 {{ page }} 頁{% endif %}</b>'],
            '程式' => ['自訂<script>alert(1)</script>', '自訂'],
            '事件屬性' => ['<img src="x" alt="" onerror="alert(1)">', '<img src="x" alt="" />'],
            '沒有結尾的標籤' => ['<img src="x" alt="" onerror="alert(1)" ', '<img src="x" alt="" />'],
            '程式網址' => ['<a href="javascript:alert(1)">按我</a>', '<a>按我</a>'],
            'Twig 語法裡藏屬性' => ['<b title="{{ " onclick="alert(1)" x=" }}">x</b>', '<b title="{{">x</b>'],
        ];
    }

    /**
     * @dataProvider labelContents
     */
    public function testDangerousHtmlIsRemovedFromLabels($content, $expected) {
        $this->actingAs(1);

        $this->send('/backend/label/update', ['name' => 'label.title', 'content' => $content]);

        $this->assertSame($expected, load_data('i18n/' . LANGUAGE . '/label')['title'] ?? '');
    }

}
