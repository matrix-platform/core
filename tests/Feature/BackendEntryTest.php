<?php

namespace Tests\Feature;

use Tests\Support\BackendTestCase;

/**
 * 前端第一次開啟網址（帶 Matrix-Entry）時，連結不能直接執行寫入。
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class BackendEntryTest extends BackendTestCase {

    protected function setUp(): void {
        parent::setUp();

        $_SERVER['HTTP_MATRIX_ENTRY'] = '1';
        set_cfg('backend.entry-confirmation', 'raw.php');
        $this->actingAs(1);
    }

    public function pages() {
        return [
            '清單' => ['/backend/member', ['p' => '1']],
            '內容' => ['/backend/user/1', []],
            '新增表單' => ['/backend/menu/new', []],
            '複製表單' => ['/backend/menu/new/1', []],
            '設定清單' => ['/backend/cfg/base', []],
            '設定內容' => ['/backend/cfg/base/system', []],
            '自訂設定頁' => ['/backend/privacy-policy', []],
            '首頁' => ['/backend/overview', []],
        ];
    }

    /**
     * @dataProvider pages
     */
    public function testPagesOpenNormally($path, array $form) {
        $json = $this->send($path, $form)->json();

        $this->assertTrue($json['success']);
        $this->assertArrayNotHasKey('title', $json);
    }

    public function testWritesAreNotExecuted() {
        $member = $this->seedMember();
        $before = $this->row('SELECT * FROM base_member');

        $requests = [
            '/backend/menu/insert' => ['title' => 'x'],
            "/backend/member/update/{$member['id']}" => ['username' => 'hijacked'],
            "/backend/member/delete/{$member['id']}" => ['confirm' => '1'],
            '/backend/cfg/base/update/system' => ['debug' => 'true'],
            '/backend/privacy-policy/update' => ['content' => 'x'],
        ];

        foreach ($requests as $path => $form) {
            $this->assertSame(['type' => 'home', 'message' => i18n('error.entry-denied')], $this->send($path, $form)->json(), $path);
        }

        $this->assertSame($before, $this->row('SELECT * FROM base_member'));
        $this->assertSame(0, (int) $this->value('SELECT COUNT(*) FROM base_menu'));
        $this->assertDirectoryDoesNotExist(APP_DATA . 'cfg');
    }

    public function testCustomActionsAskFirst() {
        $member = $this->seedMember();

        $switch = $this->send("/backend/member/switch/{$member['id']}")->json();
        $label = $this->send('/backend/label/update', ['name' => 'label.title', 'content' => 'x'])->json();
        $logout = $this->send('/backend/user/logout')->json();

        $this->assertSame(['success' => true, 'title' => ''], $switch);
        $this->assertSame(['success' => true, 'title' => ''], $label);
        $this->assertSame(['success' => true, 'title' => null], $logout);
        $this->assertArrayNotHasKey('Member', $_SESSION);
        $this->assertArrayHasKey('User', $_SESSION);
        $this->assertDirectoryDoesNotExist(APP_DATA . 'i18n');
    }

    public function testConfirmationNamesTheFunction() {
        $this->assertSame(i18n('menu/common.label'), $this->send('/backend/label', ['name' => 'label.title'])->json()['title']);
    }

    public function testCustomActionIsNotExecutedWithoutAConfirmationView() {
        set_cfg('backend.entry-confirmation', null);
        $member = $this->seedMember();

        $this->assertSame('home', $this->send("/backend/member/switch/{$member['id']}")->json()['type']);
        $this->assertArrayNotHasKey('Member', $_SESSION);
    }

    public function testPermissionIsCheckedBeforeAsking() {
        $_SESSION = [];
        $this->exec("INSERT INTO base_user (id, username, begin_date, disabled) VALUES (6000, 'temp', '2020-01-01', FALSE)");
        $_SESSION['User'] = $this->row('SELECT * FROM base_user WHERE id = 6000');

        $this->assertSame(403, $this->send('/backend/label')->status());
    }

    public function testActionsRunWhenNotOpenedFromTheAddressBar() {
        unset($_SERVER['HTTP_MATRIX_ENTRY']);
        $member = $this->seedMember();

        $this->assertTrue($this->send("/backend/member/delete/{$member['id']}", ['confirm' => '1'])->json()['success']);
        $this->assertSame(0, (int) $this->value('SELECT COUNT(*) FROM base_member'));
    }

}
