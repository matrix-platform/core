<?php

namespace Tests\Feature;

use matrix\db\Model;
use matrix\web\backend\ListController;
use Tests\Support\DatabaseTestCase;

class ListControllerTest extends DatabaseTestCase {

    private $alice;
    private $total;

    protected function setUp(): void {
        parent::setUp();

        Model::enableAdministration();

        $_GET = [];
        $_POST = [];

        $this->alice = model('Member')->insert(['username' => 'alice', 'password' => 'Alice123', 'name' => 'Alice', 'mobile' => '0911111111', 'mail' => 'alice@example.test', 'disabled' => false]);

        model('Member')->insert(['username' => 'bob', 'password' => 'Bob12345', 'name' => 'Bob', 'mobile' => '0922222222', 'disabled' => false]);
        model('Member')->insert(['username' => 'carol', 'password' => 'Carol123', 'name' => 'Carol', 'mobile' => '0933333333', 'disabled' => false]);
        model('Member')->insert(['username' => 'dave', 'password' => 'Dave1234', 'name' => 'Dave', 'mobile' => '0944444444', 'disabled' => true]);

        $this->total = 4;
        $this->alice = model('Member')->get($this->alice['id']);
    }

    protected function tearDown(): void {
        $_GET = [];
        $_POST = [];
    }

    private function memberList() {
        return require APP_HOME . 'controller/backend/member.php';
    }

    private function list($controller, array $query) {
        $_GET = $query;

        $controller->method('GET');

        return (function () {
            $this->init();

            $form = $this->preprocess($this->wrap());

            return [$form, $this->process($form)];
        })->call($controller);
    }

    private function search(array $search) {
        return base64_urlencode(json_encode($search));
    }

    public function testRawFormWouldLeakHiddenColumn() {
        $controller = $this->memberList();

        $result = (function () {
            $this->init();

            return $this->process(['password' => $this->table()->model()->get(func_get_arg(0))['password']]);
        })->call($controller, $this->alice['id']);

        $this->assertSame(1, (int) $result['count']);
    }

    public function testHiddenColumnIsStripped() {
        [$form, $result] = $this->list($this->memberList(), ['password' => $this->alice['password']]);

        $this->assertArrayNotHasKey('password', $form);
        $this->assertSame($this->total, (int) $result['count']);
    }

    public function testHiddenColumnFilterDoesNotChangeCount() {
        [, $right] = $this->list($this->memberList(), ['password' => $this->alice['password']]);
        [, $wrong] = $this->list($this->memberList(), ['password' => 'not-a-hash']);
        [, $none] = $this->list($this->memberList(), []);

        $this->assertSame((int) $none['count'], (int) $right['count']);
        $this->assertSame((int) $none['count'], (int) $wrong['count']);
        $this->assertSame($this->total, (int) $none['count']);
    }

    public function testHiddenColumnArrayFilterIsStripped() {
        [$form, $result] = $this->list($this->memberList(), ['password' => [$this->alice['password'], 'x']]);

        $this->assertArrayNotHasKey('password', $form);
        $this->assertSame($this->total, (int) $result['count']);
    }

    /**
     * @dataProvider unlistedColumns
     */
    public function testColumnsOutsideListAreStripped($name, $value) {
        [$form, $result] = $this->list($this->memberList(), [$name => $value]);

        $this->assertArrayNotHasKey($name, $form);
        $this->assertSame($this->total, (int) $result['count']);
    }

    public function unlistedColumns() {
        return [
            'id' => ['id', '1'],
            'avatar' => ['avatar', 'x.png'],
        ];
    }

    public function testIdFilterIsStrippedEvenForExistingId() {
        [$form, $result] = $this->list($this->memberList(), ['id' => (string) $this->alice['id']]);

        $this->assertArrayNotHasKey('id', $form);
        $this->assertSame($this->total, (int) $result['count']);
    }

    public function testDottedKeysAreStripped() {
        $query = [
            'creator.username' => 'zzz',
            'member.mobile' => ['0911111111'],
            'group.title' => 'x',
            'a.b.c' => '1',
        ];

        [$form, $result] = $this->list($this->memberList(), $query);

        foreach (array_keys($query) as $name) {
            $this->assertArrayNotHasKey($name, $form);
        }

        $this->assertSame($this->total, (int) $result['count']);
    }

    public function testDottedKeyOfVisibleColumnIsStripped() {
        [$form, $result] = $this->list($this->memberList(), ['.mobile' => '0911111111', 'mobile.' => '0911111111']);

        $this->assertArrayNotHasKey('.mobile', $form);
        $this->assertArrayNotHasKey('mobile.', $form);
        $this->assertSame($this->total, (int) $result['count']);
    }

    public function testVisibleColumnStillFilters() {
        [$form, $result] = $this->list($this->memberList(), ['mobile' => '0911111111']);

        $this->assertSame('0911111111', $form['mobile']);
        $this->assertSame(1, (int) $result['count']);
        $this->assertSame($this->alice['id'], $result['data'][0]['id']);
    }

    public function testVisibleColumnArrayFilter() {
        [, $result] = $this->list($this->memberList(), ['username' => ['alice', 'bob', 'nobody']]);

        $this->assertSame(2, (int) $result['count']);
    }

    public function testVisibleBooleanColumnFilters() {
        [, $result] = $this->list($this->memberList(), ['disabled' => true]);

        $this->assertSame(1, (int) $result['count']);
    }

    public function testVisibleAndHiddenTogether() {
        [$form, $result] = $this->list($this->memberList(), ['username' => 'bob', 'password' => $this->alice['password']]);

        $this->assertArrayNotHasKey('password', $form);
        $this->assertSame(1, (int) $result['count']);
        $this->assertSame('bob', $result['data'][0]['username']);
    }

    public function testPagingAndCustomParamsAreKept() {
        [$form, $result] = $this->list($this->memberList(), ['p' => '2', 's' => '3', 'o' => '-username', 'custom' => 'x', 'g' => null]);

        $this->assertSame('2', $form['p']);
        $this->assertSame('3', $form['s']);
        $this->assertSame('-username', $form['o']);
        $this->assertSame('x', $form['custom']);
        $this->assertSame(3, $result['size']);
        $this->assertSame(2, $result['page']);
        $this->assertSame($this->total, (int) $result['count']);
        $this->assertCount(1, $result['data']);
        $this->assertSame('alice', $result['data'][0]['username']);
    }

    public function testIntegerKeysAreKept() {
        [$form, $result] = $this->list($this->memberList(), ['x', 'y']);

        $this->assertSame('x', $form[0]);
        $this->assertSame($this->total, (int) $result['count']);
    }

    public function testExportStillStripsHiddenColumns() {
        [$form, $result] = $this->list($this->memberList(), ['export' => '1', 'password' => $this->alice['password'], 'username' => ['alice', 'bob']]);

        $this->assertArrayNotHasKey('password', $form);
        $this->assertSame(2, (int) $result['count']);
        $this->assertSame(0, $result['size']);
    }

    public function testExportArgsRestrictRows() {
        [, $result] = $this->list($this->memberList(), ['export' => '1', 'args' => [$this->alice['id']]]);

        $this->assertSame(1, (int) $result['count']);
    }

    public function testSearchByVisibleColumn() {
        [, $result] = $this->list($this->memberList(), ['q' => $this->search(['username' => 'ali'])]);

        $this->assertSame(1, (int) $result['count']);
        $this->assertSame('alice', $result['data'][0]['username']);
    }

    public function testSearchIgnoresHiddenColumns() {
        [, $result] = $this->list($this->memberList(), ['q' => $this->search(['password' => $this->alice['password'], 'id' => $this->alice['id']])]);

        $this->assertSame($this->total, (int) $result['count']);
    }

    public function testSearchCombinedWithVisibleFilter() {
        [, $result] = $this->list($this->memberList(), ['q' => $this->search(['name' => ['Ali', 'Bo']]), 'disabled' => false]);

        $this->assertSame(2, (int) $result['count']);
    }

    public function testPreprocessInjectedStringKeyStillApplies() {
        $controller = new ListControllerScopedMembers();
        $controller->inject = ['password' => $this->alice['password']];

        [$form, $result] = $this->list($controller, ['password' => 'attacker-value']);

        $this->assertSame($this->alice['password'], $form['password']);
        $this->assertSame(1, (int) $result['count']);
    }

    public function testPreprocessInjectedCriterionStillApplies() {
        $controller = new ListControllerScopedMembers();
        $controller->inject = [$controller->table()->id->equal($this->alice['id'])];

        [, $result] = $this->list($controller, ['password' => 'nope', 'creator.username' => 'x']);

        $this->assertSame(1, (int) $result['count']);
    }

    public function testPreprocessScopeCannotBeOverriddenByUser() {
        $controller = new ListControllerScopedMembers();
        $controller->inject = ['disabled' => false];

        [$form, $result] = $this->list($controller, ['disabled' => true]);

        $this->assertFalse($form['disabled']);
        $this->assertSame(3, (int) $result['count']);
    }

    public function testDefaultColumnsHidePasswordAndId() {
        [$form, $result] = $this->list(new ListControllerScopedMembers(), ['password' => $this->alice['password'], 'id' => $this->alice['id'], 'mail' => 'alice@example.test']);

        $this->assertArrayNotHasKey('password', $form);
        $this->assertArrayNotHasKey('id', $form);
        $this->assertSame(1, (int) $result['count']);
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testUserListKeepsScopeAndStripsHiddenColumns() {
        define('USER_ID', 5000);

        model('User')->insert(['id' => 5000, 'username' => 'boss', 'password' => 'Boss1234', 'begin_date' => '2020-01-01', 'disabled' => false]);

        $controller = require APP_HOME . 'controller/backend/user.php';

        [, $all] = $this->list($controller, []);

        $this->assertSame(2, (int) $all['count']);
        $this->assertNotContains(1, array_column($all['data'], 'id'));

        [$form, $result] = $this->list(require APP_HOME . 'controller/backend/user.php', ['id' => '1', 'password' => model('User')->get(5000)['password']]);

        $this->assertArrayNotHasKey('id', $form);
        $this->assertArrayNotHasKey('password', $form);
        $this->assertSame(2, (int) $result['count']);

        [, $root] = $this->list(require APP_HOME . 'controller/backend/user.php', ['username' => 'root@matrix']);

        $this->assertSame(0, (int) $root['count']);
    }

}

class ListControllerScopedMembers extends ListController {

    public $inject = [];

    public function __construct() {
        parent::__construct('Member');
    }

    protected function preprocess($form) {
        foreach ($this->inject as $name => $value) {
            if (is_int($name)) {
                $form[] = $value;
            } else {
                $form[$name] = $value;
            }
        }

        return $form;
    }

}
