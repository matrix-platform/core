<?php

namespace Tests\Feature;

use matrix\db\Model;
use Tests\Support\DatabaseTestCase;

class ModelCrudTest extends DatabaseTestCase {

    private $model;

    protected function setUp(): void {
        parent::setUp();

        $this->model = new Model(db(), table('Group'));
    }

    private function seedGroups(...$titles) {
        return array_map(function ($title) {
            return $this->model->insert(['title' => $title]);
        }, $titles);
    }

    private function logs($id) {
        $statement = self::pdo()->prepare('SELECT type, controller, user_id, member_id, ip, data_type, previous, current FROM base_manipulation_log WHERE data_id = ? ORDER BY id');
        $statement->execute([$id]);

        return $statement->fetchAll(\PDO::FETCH_ASSOC);
    }

    private function titles(array $rows) {
        return array_column($rows, 'title');
    }

    public function testInsertGeneratesIdAndReturnsStoredRow() {
        $row = $this->model->insert(['title' => 'ops']);

        $this->assertGreaterThanOrEqual(10000000, $row['id']);
        $this->assertSame(['id' => $row['id'], 'title' => 'ops'], $this->model->get($row['id']));
        $this->assertSame('ops', $this->model->find(['title' => 'ops'])['title']);
    }

    public function testEmptyStringIsReadBackAsNull() {
        $row = $this->model->insert(['title' => '']);

        $this->assertNull($this->model->get($row['id'])['title']);
    }

    public function testInsertWritesManipulationLog() {
        $row = $this->model->insert(['title' => '營運']);
        $logs = $this->logs($row['id']);

        $this->assertCount(1, $logs);
        $this->assertSame(Model::INSERT, $logs[0]['type']);
        $this->assertSame('/test', $logs[0]['controller']);
        $this->assertSame('127.0.0.1', $logs[0]['ip']);
        $this->assertSame('Group', $logs[0]['data_type']);
        $this->assertNull($logs[0]['previous']);
        $this->assertSame('{"title":"營運"}', $logs[0]['current']);
    }

    public function testUpdateChangesRowAndLogsDiff() {
        [$row] = $this->seedGroups('old');

        $this->assertSame('new', $this->model->update(['id' => $row['id'], 'title' => 'new'])['title']);
        $this->assertSame('new', $this->model->get($row['id'])['title']);

        $log = $this->logs($row['id'])[1];

        $this->assertSame(Model::UPDATE, $log['type']);
        $this->assertSame('{"title":"old"}', $log['previous']);
        $this->assertSame('{"title":"new"}', $log['current']);
    }

    public function testUpdateKeepsAbsentColumnsAndSkipsLogWhenUnchanged() {
        [$row] = $this->seedGroups('same');

        $this->model->update(['id' => $row['id']]);
        $this->model->update(['id' => $row['id'], 'title' => 'same']);

        $this->assertSame('same', $this->model->get($row['id'])['title']);
        $this->assertCount(1, $this->logs($row['id']));
    }

    public function testUpdateAndDeleteMissingRowReturnNull() {
        $this->assertNull($this->model->update(['id' => 1, 'title' => 'x']));
        $this->assertNull($this->model->delete(1));
    }

    public function testDeleteRemovesRowAndLogs() {
        [$a, $b] = $this->seedGroups('a', 'b');

        $this->assertSame('a', $this->model->delete($a['id'])['title']);
        $this->assertSame('b', $this->model->delete($b)['title']);
        $this->assertSame([], $this->model->query());

        $log = $this->logs($a['id'])[1];

        $this->assertSame(Model::DELETE, $log['type']);
        $this->assertSame('{"title":"a"}', $log['previous']);
        $this->assertNull($log['current']);
    }

    public function testHistoryReturnsNewestFirstWithDecodedPayload() {
        [$row] = $this->seedGroups('h1');
        $this->model->update(['id' => $row['id'], 'title' => 'h2']);

        $history = $this->model->history($row['id']);

        $this->assertSame([Model::UPDATE, Model::INSERT], array_column($history, 'type'));
        $this->assertSame(['title' => 'h1'], $history[0]['previous']);
        $this->assertSame(['title' => 'h2'], $history[0]['current']);
        $this->assertNull($history[1]['previous']);
        $this->assertNull($history[0]['user']);
    }

    public function testQueryConditionsOrderAndPaging() {
        $this->seedGroups('c', 'a', 'e', 'b', 'd');

        $this->assertSame(['a', 'b', 'c', 'd', 'e'], $this->titles($this->model->query()));
        $this->assertSame(['e', 'd'], $this->titles($this->model->query([], '-title', 2)));
        $this->assertSame(['c', 'd'], $this->titles($this->model->query([], true, 2, 2)));
        $this->assertSame(['e'], $this->titles($this->model->query([], true, 2, 3)));
        $this->assertSame(['a', 'c'], $this->titles($this->model->query(['title' => ['a', 'c', 'z']])));
        $this->assertSame([], $this->model->query(['title' => []]));
        $this->assertCount(5, $this->model->query([], ['?']));
        $this->assertSame(5, (int) $this->model->count());
        $this->assertSame(2, (int) $this->model->count(['title' => ['a', 'b']]));
    }

    public function testLikeIsCaseSensitiveUnlessRequested() {
        $this->seedGroups('Alpha', 'alpine');
        $title = table('Group')->title;

        $this->assertSame(['alpine'], $this->titles($this->model->query([$title->like('alp%')])));
        $this->assertCount(2, $this->model->query([$title->like('alp%', true)]));
    }

    public function testValuesAreBoundNotInterpolated() {
        $this->seedGroups('keep');

        $this->assertSame([], $this->model->query(['title' => "x' OR '1'='1"]));

        $row = $this->model->insert(['title' => "O'Brien; DROP TABLE base_group"]);

        $this->assertSame("O'Brien; DROP TABLE base_group", $this->model->get($row['id'])['title']);
    }

    public function testFindRequiresExactlyOneMatch() {
        $this->seedGroups('x', 'y');

        $this->assertNull($this->model->find([]));
        $this->assertNull($this->model->find(['title' => 'none']));
    }

    public function testQuerySelectedColumns() {
        $this->seedGroups('only');

        $this->assertSame([['title' => 'only']], $this->model->query([], false, 0, 1, ['title']));
    }

    public function testUnknownOrderColumnIsIgnored() {
        $this->seedGroups('b', 'a');

        $this->assertCount(2, $this->model->query([], ['nope'], 0, 1, ['title']));
    }

    public function testEnableDisableTimeFilter() {
        $page = (new Model(db(), table('Page')))->enableFilter(false);

        foreach ([
            'live' => ['2000-01-01 00:00:00', null],
            'until-later' => ['2000-01-01 00:00:00', '2999-01-01 00:00:00'],
            'expired' => ['2000-01-01 00:00:00', '2001-01-01 00:00:00'],
            'future' => ['2999-01-01 00:00:00', null],
            'never' => [null, null],
        ] as $path => [$enable, $disable]) {
            $page->insert(['path' => $path, 'title' => $path, 'enable_time' => $enable, 'disable_time' => $disable]);
        }

        $page->enableFilter();

        $this->assertSame(['live', 'until-later'], array_column($page->query(), 'path'));
        $this->assertSame(2, (int) $page->count());

        $page->enableFilter(false);

        $this->assertSame(5, (int) $page->count());
    }

    public function testBooleanAndDefaultValuesRoundTrip() {
        $page = (new Model(db(), table('Page')))->enableFilter(false);
        $row = $page->insert(['path' => 'p', 'title' => 't', 'fluid' => 'on', 'header' => 'false']);
        $stored = $page->get($row['id']);

        $this->assertTrue($stored['fluid']);
        $this->assertFalse($stored['header']);
        $this->assertTrue($stored['footer']);
        $this->assertNull($stored['color']);
    }

    public function testRankingIsAssignedInInsertionOrderAndSortsByDefault() {
        $menu = (new Model(db(), table('Menu')))->enableFilter(false);
        $first = $menu->insert(['title' => 'first']);
        $second = $menu->insert(['title' => 'second']);

        $this->assertSame($first['ranking'] + 100, $second['ranking']);
        $this->assertSame(['first', 'second'], array_column($menu->query(), 'title'));
        $this->assertSame(['second', 'first'], array_column($menu->query([], '-ranking'), 'title'));
    }

    public function testToStringUsesTitleColumnOrClosure() {
        [$row] = $this->seedGroups('shown');

        $this->assertSame('shown', $this->model->toString($row));
        $this->assertNull((new Model(db(), table('SystemLog')))->toString(['id' => 1]));

    }

    public function testClosureTitleReceivesRowData() {
        $custom = table('Group', false)->title(function ($data) {
            return "#{$data['title']}";
        });

        $this->assertSame('#shown', (new Model(db(), $custom))->toString(['id' => 1, 'title' => 'shown']));
    }

    public function testUntraceableTableWritesNoLog() {
        $token = new Model(db(), table('AuthToken'));
        $row = $token->insert(['token' => 't1', 'type' => 1, 'target_id' => 5]);

        $this->assertSame([], $this->logs($row['id']));
    }

    public function testUntraceableColumnIsLeftOutOfUpdateDiff() {
        $member = new Model(db(), table('Member'));
        $row = $member->insert(['username' => 'u1', 'password' => 'first']);

        $member->update(['id' => $row['id'], 'password' => 'second']);

        $this->assertSame('second', $member->get($row['id'])['password']);
        $this->assertCount(1, $this->logs($row['id']));
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testLogRecordsSignedInUserAndHistoryShowsName() {
        define('USER_ID', 2);
        define('MEMBER_ID', 77);

        [$row] = $this->seedGroups('who');

        $this->assertSame(2, $this->logs($row['id'])[0]['user_id']);
        $this->assertSame(77, $this->logs($row['id'])[0]['member_id']);
        $this->assertSame('admin', $this->model->history($row['id'])[0]['user']);
    }

}
