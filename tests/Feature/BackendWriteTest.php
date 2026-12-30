<?php

namespace Tests\Feature;

use matrix\web\backend\DeleteController;
use Tests\Support\BackendTestCase;

/**
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class BackendWriteTest extends BackendTestCase {

    protected function setUp(): void {
        parent::setUp();

        $this->actingAs(1);
    }

    private function member(array $data = []) {
        return $data + ['username' => 'alice', 'name' => 'Alice', 'mobile' => '0911111111', 'disabled' => 'false'];
    }

    private function page($path, array $data = []) {
        return $this->seed('Page', $data + ['path' => $path, 'title' => $path]);
    }

    private function memberCount() {
        return (int) $this->value('SELECT COUNT(*) FROM base_member');
    }

    public function testInsertStoresTrimmedValuesAndHashesPassword() {
        $json = $this->send('/backend/member/insert', $this->member(['name' => '  Alice  ', 'password' => 'Alice123', 'mail' => '   ', 'unknown' => 'x']))->json();

        $this->assertTrue($json['success']);

        $row = $this->row('SELECT * FROM base_member');

        $this->assertSame('Alice', $row['name']);
        $this->assertNull($row['mail']);
        $this->assertFalse($row['disabled']);
        $this->assertTrue(password_verify('Alice123', $row['password']));
        $this->assertSame(1, (int) $this->value("SELECT COUNT(*) FROM base_manipulation_log WHERE type = 1 AND data_type = 'Member' AND user_id = 1"));
    }

    /**
     * @dataProvider invalidMembers
     */
    public function testInsertValidationFailureWritesNothing(array $data, array $errors) {
        $json = $this->send('/backend/member/insert', $data)->json();

        $this->assertSame($errors, $this->errors($json));
        $this->assertSame(0, $this->memberCount());
    }

    public function invalidMembers() {
        return [
            'missing username' => [['name' => 'x', 'disabled' => 'false'], ['username:required']],
            'blank username' => [['username' => '  ', 'disabled' => 'false'], ['username:required']],
            'bad mobile' => [['username' => 'u', 'mobile' => 'abc', 'disabled' => 'false'], ['mobile:regex']],
            'bad mail' => [['username' => 'u', 'mail' => 'nope', 'disabled' => 'false'], ['mail:email']],
            'bad boolean' => [['username' => 'u', 'disabled' => 'maybe'], ['disabled:boolean']],
        ];
    }

    public function testInsertRejectsDuplicatedUsername() {
        $this->seedMember();

        $json = $this->send('/backend/member/insert', $this->member())->json();

        $this->assertSame(['username:duplicated'], $this->errors($json));
        $this->assertSame(1, $this->memberCount());
    }

    public function testUpdateKeepsOwnUsernameAndPasswordWhenPasswordIsBlank() {
        $alice = $this->seedMember();
        $hash = $this->value('SELECT password FROM base_member');

        $json = $this->send("/backend/member/update/{$alice['id']}", $this->member(['name' => 'Alicia', 'password' => '']))->json();

        $this->assertTrue($json['success']);
        $this->assertSame('Alicia', $this->value('SELECT name FROM base_member'));
        $this->assertSame($hash, $this->value('SELECT password FROM base_member'));
        $this->assertSame('{"name":"Alicia"}', $this->value('SELECT current FROM base_manipulation_log WHERE type = 2'));
    }

    public function testUpdateChangesPassword() {
        $alice = $this->seedMember();

        $this->send("/backend/member/update/{$alice['id']}", $this->member(['password' => 'Fresh123']));

        $this->assertTrue(password_verify('Fresh123', $this->value('SELECT password FROM base_member')));
    }

    public function testUpdateTakesIdFromPathNotFromForm() {
        $alice = $this->seedMember();
        $bob = $this->seedMember(['username' => 'bob', 'name' => 'Bob']);

        $this->send("/backend/member/update/{$alice['id']}", $this->member(['id' => (string) $bob['id'], 'name' => 'Changed']));

        $this->assertSame('Changed', $this->value('SELECT name FROM base_member WHERE id = ?', [$alice['id']]));
        $this->assertSame('Bob', $this->value('SELECT name FROM base_member WHERE id = ?', [$bob['id']]));
    }

    public function testUpdateRejectsAnotherMembersUsername() {
        $this->seedMember();
        $bob = $this->seedMember(['username' => 'bob', 'name' => 'Bob']);

        $json = $this->send("/backend/member/update/{$bob['id']}", $this->member())->json();

        $this->assertSame(['username:duplicated'], $this->errors($json));
        $this->assertSame('bob', $this->value('SELECT username FROM base_member WHERE id = ?', [$bob['id']]));
    }

    public function testUpdateMissingRow() {
        $json = $this->send('/backend/member/update/999', $this->member())->json();

        $this->assertSame('error.data-not-found', $json['error']);
        $this->assertSame(0, $this->memberCount());
    }

    public function testDeleteWithoutConfirmationOnlyAsks() {
        set_cfg('backend.delete-confirmation', 'raw.php');
        $alice = $this->seedMember();

        $json = $this->send("/backend/member/delete/{$alice['id']}")->json();

        $this->assertSame([(string) $alice['id']], $json['args']);
        $this->assertArrayNotHasKey('success', $json);
        $this->assertSame(1, $this->memberCount());
    }

    public function testDeleteSeveralRowsFromFormArgs() {
        $alice = $this->seedMember();
        $bob = $this->seedMember(['username' => 'bob']);
        $this->seedMember(['username' => 'carol']);

        $json = $this->send('/backend/member/delete', ['args' => [(string) $alice['id'], (string) $bob['id']], 'confirm' => '1'])->json();

        $this->assertCount(2, $json['list']);
        $this->assertSame('carol', $this->value('SELECT username FROM base_member'));
        $this->assertSame(1, $this->memberCount());
    }

    public function testDeleteRemovesNothingWhenOneRowIsMissing() {
        $alice = $this->seedMember();
        $bob = $this->seedMember(['username' => 'bob']);

        $json = $this->send('/backend/member/delete', ['args' => [(string) $alice['id'], '999', (string) $bob['id']], 'confirm' => '1'])->json();

        $this->assertSame('error.delete-outdated', $json['error']);
        $this->assertSame(2, $this->memberCount());
    }

    public function testSoftDeletedRowsAreReportedAsMissing() {
        // 網站會覆寫 delete() 改成標記刪除，資料列仍查得到
        $alice = $this->seedMember();
        $controller = new class('Member') extends DeleteController {

            protected function delete($table, $id) {
                $data = $table->model()->find(['id' => $id, 'disabled' => false]);

                return $data ? $table->model()->update(['disabled' => true] + $data) : null;
            }

        };
        $delete = function (array $ids) use ($controller) {
            return $this->process(['args' => $ids, 'confirm' => '1']);
        };

        $first = $delete->call($controller->args([]), [(string) $alice['id'], (string) $alice['id']]);
        $second = $delete->call($controller, [(string) $alice['id']]);

        $this->assertTrue($first['success']);
        $this->assertSame('error.data-not-found', $second['error']);
    }

    public function testDeleteAcceptsRepeatedRowsAndRowsRemovedByCascade() {
        $alice = $this->seedMember();
        $root = $this->seed('Menu', ['title' => 'root']);
        $child = $this->seed('Menu', ['title' => 'child', 'parent_id' => $root['id']]);

        $members = $this->send('/backend/member/delete', ['args' => [(string) $alice['id'], (string) $alice['id']], 'confirm' => '1'])->json();
        $menus = $this->send('/backend/menu/delete', ['args' => [(string) $root['id'], (string) $child['id']], 'confirm' => '1'])->json();

        $this->assertTrue($members['success']);
        $this->assertSame(0, $this->memberCount());
        $this->assertTrue($menus['success']);
        $this->assertSame(0, (int) $this->value('SELECT COUNT(*) FROM base_menu'));
    }

    /**
     * @dataProvider emptyDeletions
     */
    public function testDeleteWithNothingToDelete(array $form) {
        $this->seedMember();

        $json = $this->send('/backend/member/delete', $form)->json();

        $this->assertSame('error.data-not-found', $json['error']);
        $this->assertSame(1, $this->memberCount());
    }

    public function emptyDeletions() {
        return [
            'no args' => [['confirm' => '1']],
            'scalar args' => [['args' => '1', 'confirm' => '1']],
            'unknown id' => [['args' => ['999'], 'confirm' => '1']],
        ];
    }

    public function testDeleteCascadesThroughMenuTreeOnly() {
        $root = $this->seed('Menu', ['title' => 'root']);
        $child = $this->seed('Menu', ['title' => 'child', 'parent_id' => $root['id']]);
        $this->seed('Menu', ['title' => 'grandchild', 'parent_id' => $child['id']]);
        $this->seed('Menu', ['title' => 'sibling']);

        $json = $this->send("/backend/menu/delete/{$root['id']}", ['confirm' => '1'])->json();

        $this->assertTrue($json['success']);
        $this->assertSame('sibling', $this->value("SELECT string_agg(title, ',') FROM base_menu"));
    }

    public function testDeletingProtectedUserRollsBackTheWholeBatch() {
        $this->exec("INSERT INTO base_user (id, username, begin_date, disabled) VALUES (6000, 'temp', '2020-01-01', FALSE)");

        $json = $this->send('/backend/user/delete', ['args' => ['6000', '2'], 'confirm' => '1'])->json();

        $this->assertSame('error.permission-denied', $json['error']);
        $this->assertSame(3, (int) $this->value('SELECT COUNT(*) FROM base_user'));
    }

    public function testSublistInsertTakesParentFromPath() {
        $root = $this->seed('Menu', ['title' => 'root']);

        $json = $this->send("/backend/menu/{$root['id']}/item/insert", ['title' => 'child', 'parent_id' => '999'])->json();

        $this->assertTrue($json['success']);
        $this->assertSame($root['id'], (int) $this->value("SELECT parent_id FROM base_menu WHERE title = 'child'"));
    }

    public function testSublistInsertUnderMissingParentIsRejected() {
        $json = $this->send('/backend/menu/999/item/insert', ['title' => 'orphan'])->json();

        $this->assertSame(['parent_id:not-found'], $this->errors($json));
        $this->assertSame(0, (int) $this->value('SELECT COUNT(*) FROM base_menu'));
    }

    public function testInsertFromCloneableSourceCopiesChildren() {
        set_cfg('backend.cloneable-table', 'Page|Block|BlockItem');

        $source = $this->page('/source');
        $block = $this->seed('Block', ['page_id' => $source['id'], 'module' => 'm', 'title' => 'block']);
        $this->seed('BlockItem', ['block_id' => $block['id'], 'title' => 'item']);

        $copy = $this->send("/backend/page/insert/{$source['id']}", ['path' => '/copy', 'title' => 'copy', 'fluid' => 'false', 'bulletin' => 'true', 'header' => 'true', 'footer' => 'true'])->json()['data'];

        $copiedBlock = $this->row('SELECT * FROM base_block WHERE page_id = ?', [$copy['id']]);

        $this->assertSame('block', $copiedBlock['title']);
        $this->assertSame(1, (int) $this->value("SELECT COUNT(*) FROM base_block_item WHERE title = 'item' AND block_id = ?", [$copiedBlock['id']]));
        $this->assertSame(2, (int) $this->value('SELECT COUNT(*) FROM base_block'));
        $this->assertSame(2, (int) $this->value('SELECT COUNT(*) FROM base_block_item'));
    }

    public function testBlankFormForCloneDropsScheduleAndRanking() {
        set_cfg('backend.cloneable-table', 'Page');

        $source = $this->page('/source', ['enable_time' => '2020-01-01 00:00:00']);

        $data = $this->send("/backend/page/new/{$source['id']}")->json()['data'];

        $this->assertSame('/source', $data['title']);
        // Page 以 path 作排序欄位，複製時一併清掉
        $this->assertArrayNotHasKey('path', $data);
        $this->assertArrayNotHasKey('enable_time', $data);
        $this->assertArrayNotHasKey('disable_time', $data);
    }

    public function testCloningTopLevelMenuStaysTopLevel() {
        set_cfg('backend.cloneable-table', 'Menu');

        $source = $this->seed('Menu', ['title' => 'source']);

        $copy = $this->send("/backend/menu/insert/{$source['id']}", ['title' => 'copy'])->json()['data'];

        $this->assertNull($copy['parent_id']);
    }

    public function testCloneFormOfTopLevelMenuIsFilledFromSource() {
        set_cfg('backend.cloneable-table', 'Menu');

        $source = $this->seed('Menu', ['title' => 'source']);

        $data = $this->send("/backend/menu/new/{$source['id']}")->json()['data'];

        $this->assertSame('source', $data['title']);
        $this->assertNull($data['parent_id']);
    }

    public function testCloningTopLevelMenuCopiesChildren() {
        set_cfg('backend.cloneable-table', 'Menu');

        $source = $this->seed('Menu', ['title' => 'source']);
        $this->seed('Menu', ['title' => 'child', 'parent_id' => $source['id']]);

        $copy = $this->send("/backend/menu/insert/{$source['id']}", ['title' => 'copy'])->json()['data'];

        $this->assertSame(1, (int) $this->value("SELECT COUNT(*) FROM base_menu WHERE title = 'child' AND parent_id = ?", [$copy['id']]));
    }

    public function testCloningMenuIntoItselfStopsAfterOneCopy() {
        set_cfg('backend.cloneable-table', 'Menu');

        $source = $this->seed('Menu', ['title' => 'source']);
        $child = $this->seed('Menu', ['title' => 'child', 'parent_id' => $source['id']]);

        // 無限複製時用完序號而失敗，不會跑不完
        $this->exec('ALTER SEQUENCE base_id MAXVALUE ' . ($child['id'] + 50));

        try {
            $json = $this->send("/backend/menu/{$source['id']}/item/insert/{$source['id']}", ['title' => 'copy'])->json();
        } finally {
            $this->exec('ALTER SEQUENCE base_id NO MAXVALUE');
        }

        $this->assertTrue($json['success']);
        $this->assertSame(4, (int) $this->value('SELECT COUNT(*) FROM base_menu'));
        $this->assertSame(1, (int) $this->value("SELECT COUNT(*) FROM base_menu WHERE title = 'child' AND parent_id = ?", [$json['data']['id']]));
    }

    public function testCloningSubMenuCopiesChildren() {
        set_cfg('backend.cloneable-table', 'Menu');

        $top = $this->seed('Menu', ['title' => 'top']);
        $source = $this->seed('Menu', ['title' => 'source', 'parent_id' => $top['id']]);
        $this->seed('Menu', ['title' => 'child', 'parent_id' => $source['id']]);

        $copy = $this->send("/backend/menu/{$top['id']}/item/insert/{$source['id']}", ['title' => 'copy'])->json()['data'];

        $this->assertSame(1, (int) $this->value("SELECT COUNT(*) FROM base_menu WHERE title = 'child' AND parent_id = ?", [$copy['id']]));
    }

    public function testBlankFormUnderParentCarriesParentId() {
        $root = $this->seed('Menu', ['title' => 'root']);

        $data = $this->send("/backend/menu/{$root['id']}/item/new")->json()['data'];

        $this->assertSame((string) $root['id'], $data['parent_id']);
    }

    public function testGetReturnsRowWithTitle() {
        $alice = $this->seedMember();

        $data = $this->send("/backend/member/{$alice['id']}")->json()['data'];

        $this->assertSame('alice', $data['.title']);
        $this->assertSame('Alice', $data['name']);
    }

    public function testGetMissingRow() {
        $json = $this->send('/backend/member/999')->json();

        $this->assertSame('error.data-not-found', $json['error']);
    }

    public function testGetHistory() {
        set_cfg('backend.history', 'raw.php');

        $alice = $this->seedMember();
        $this->send("/backend/member/update/{$alice['id']}", $this->member(['name' => 'Alicia']));

        $json = $this->send("/backend/member/{$alice['id']}/history")->json();

        $this->assertSame([2, 1], array_column($json['history'], 'type'));
        $this->assertSame(['name' => 'Alicia'], $json['history'][0]['current']);
        $this->assertSame('root@matrix', $json['history'][0]['user']);
    }

}
