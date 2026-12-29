<?php

namespace Tests\Feature;

use matrix\db\column\FormNumber;
use matrix\db\column\Text;
use matrix\db\Model;
use matrix\web\backend\InsertController;
use matrix\db\Table;
use Tests\Support\DatabaseTestCase;

class ModelRelationTest extends DatabaseTestCase {

    protected function tearDown(): void {
        if (defined('DB_NAME')) {
            self::pdo()->exec('DROP TABLE IF EXISTS t_versioned; DROP SEQUENCE IF EXISTS t_form_number');
        }
    }

    public function testWrapperColumnsAndDottedConditions() {
        $group = model('Group')->insert(['title' => 'staff']);
        $user = new Model(db(), table('User', false));

        $user->insert(['username' => 'in_group', 'group_id' => $group['id']]);
        $user->insert(['username' => 'no_group']);

        $rows = $user->query(['group.title' => 'staff']);

        $this->assertSame(['in_group'], array_column($rows, 'username'));
        $this->assertSame('staff', $rows[0]['group_title']);
        $this->assertSame(1, (int) $user->count(['group.title' => 'staff']));

        $all = array_column($user->query([], '-group_title'), 'group_title', 'username');

        $this->assertSame('staff', reset($all));
        $this->assertNull($all['no_group']);
    }

    public function testAssociationOptions() {
        $group = model('Group')->insert(['title' => 'staff']);
        $column = table('User', false)->group_id;

        $this->assertSame([$group['id'] => ['title' => 'staff']], $column->options());
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testCompositionCounter() {
        $page = table('Page', false);
        $page->add('blocks', 'block.count');
        $model = (new Model(db(), $page))->enableFilter(false);

        $with = $model->insert(['path' => 'with', 'title' => 'w']);
        $without = $model->insert(['path' => 'without', 'title' => 'n']);

        model('Block')->enableFilter(false);
        model('Block')->insert(['page_id' => $with['id'], 'module' => 'text', 'title' => 'b1']);
        model('Block')->insert(['page_id' => $with['id'], 'module' => 'text', 'title' => 'b2']);

        $this->assertSame(2, (int) $model->get($with['id'])['blocks']);
        $this->assertSame(0, (int) $model->get($without['id'])['blocks']);
    }

    public function testParentsWalksUpSelfReferencingTree() {
        $menu = (new Model(db(), table('Menu')))->enableFilter(false);
        $root = $menu->insert(['title' => 'root', 'enable_time' => '2000-01-01 00:00:00']);
        $middle = $menu->insert(['title' => 'middle', 'parent_id' => $root['id'], 'enable_time' => '2000-01-01 00:00:00']);
        $leaf = $menu->insert(['title' => 'leaf', 'parent_id' => $middle['id'], 'enable_time' => '2000-01-01 00:00:00']);

        $parents = $menu->parents($leaf);

        $this->assertSame([$root['id'], $middle['id']], array_column($parents, 'id'));
        $this->assertSame(['root', 'middle'], array_column($parents, '.title'));
        $this->assertSame([], $menu->parents($root));
        $this->assertSame([], $menu->parents(null));
    }

    private function memberWithTypes() {
        $table = table('Member', false);
        $table->id->composite('logs', 'MemberLog', true, 'member_id');
        $table->add('types', 'logs.type');

        return new \matrix\model\Member(db(), $table);
    }

    private function types($memberId) {
        $statement = self::pdo()->prepare('SELECT type FROM base_member_log WHERE member_id = ? ORDER BY type');
        $statement->execute([$memberId]);

        return $statement->fetchAll(\PDO::FETCH_COLUMN);
    }

    public function testJunctionInsertUpdateDelete() {
        $model = $this->memberWithTypes();

        $row = $model->insert(['username' => 'j', 'types' => '1,2']);

        $this->assertSame([1, 2], $this->types($row['id']));
        $this->assertSame('1,2', $model->get($row['id'])['types']);

        $model->update(['id' => $row['id'], 'types' => '3']);

        $this->assertSame([3], $this->types($row['id']));

        $model->update(['id' => $row['id'], 'name' => 'renamed']);

        $this->assertSame([3], $this->types($row['id']));

        $model->update(['id' => $row['id'], 'types' => null]);

        $this->assertSame([], $this->types($row['id']));

        $model->update(['id' => $row['id'], 'types' => '4,5']);
        $model->delete($row['id']);

        $this->assertSame([], $this->types($row['id']));
    }

    public function testEmptyJunctionValueInsertsNothing() {
        $row = $this->memberWithTypes()->insert(['username' => 'e', 'types' => '']);

        $this->assertSame([], $this->types($row['id']));
    }

    public function testAssociationFilterClosureHidesRootUser() {
        $log = new Model(db(), table('UserLog', false));
        $log->insert(['user_id' => 1, 'type' => 1]);

        $rows = $log->query([], true, 0, 1, ['user.username']);

        $this->assertNull($rows[0]['user_username']);
    }

    public function testAssociationFilterClosureIsAppliedByFormValidation() {
        $table = table('UserLog', false);
        $controller = new class('UserLog') extends InsertController {

            public function errors($table, $form) {
                $this->table($table)->columns(['user_id']);

                return array_map(function ($error) { return "{$error['name']}:{$error['type']}"; }, $this->validate($form));
            }

        };

        $this->assertSame(['user_id:not-found'], $controller->errors($table, ['user_id' => 1]));
        $this->assertSame([], $controller->errors($table, ['user_id' => 2]));
    }

    private function versioned() {
        self::pdo()->exec('CREATE TABLE t_versioned (id INTEGER PRIMARY KEY, title TEXT, __version__ INTEGER NOT NULL)');

        $table = new Table('t_versioned', false);
        $table->name('Versioned');
        $table->add('title', Text::class);
        $table->versionable(true);

        return new Model(db(), $table);
    }

    public function testOptimisticLocking() {
        $model = $this->versioned();
        $row = $model->insert(['title' => 'v1']);

        $this->assertSame(1, $row['__version__']);
        $this->assertSame(2, $model->update(['id' => $row['id'], 'title' => 'v2', '__version__' => 1])['__version__']);
        $this->assertFalse($model->update(['id' => $row['id'], 'title' => 'stale', '__version__' => 1]));

        $stored = $model->get($row['id']);

        $this->assertSame('v2', $stored['title']);
        $this->assertSame(2, $stored['__version__']);
    }

    public function testFormNumberUsesPrefixDateAndPaddedSequence() {
        self::pdo()->exec('CREATE SEQUENCE t_form_number');

        $table = new Table('t_x');
        $table->add('no', FormNumber::class);
        $column = $table->no->prefix('A')->sequence('t_form_number')->pattern('\D')->length(4);

        $this->assertSame('AD0001', $column->generate(null));
        $this->assertSame('AD0002', $column->generate(null));
    }

}
