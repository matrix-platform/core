<?php

namespace Tests\Unit;

use matrix\db\column\Integer;
use matrix\db\column\Ranking;
use matrix\db\column\Text;
use matrix\db\column\Timestamp;
use matrix\db\Criteria;
use matrix\db\mysql\Dialect as Mysql;
use matrix\db\pgsql\Dialect as Pgsql;
use matrix\db\Table;
use PHPUnit\Framework\TestCase;

class DbDialectTest extends TestCase {

    private function table() {
        $table = new Table('t_item');
        $table->name('Item');
        $table->add('title', Text::class);
        $table->add('qty', Integer::class);

        return $table;
    }

    public function testExpressionHelpers() {
        $pg = new Pgsql();
        $my = new Mysql();

        $this->assertSame("TO_CHAR(_.t, 'YYYY-MM-DD HH24:MI:SS')", $pg->makeDateTimeExpression('_.t', 'Y-m-d H:i:s'));
        $this->assertSame("DATE_FORMAT(_.t, '%Y-%m-%d %H:%i:%s')", $my->makeDateTimeExpression('_.t', 'Y-m-d H:i:s'));
        $this->assertSame('COALESCE(a, 0)', $pg->makeDefaultExpression('a', 0));
        $this->assertSame('IFNULL(a, 0)', $my->makeDefaultExpression('a', 0));
        $this->assertSame("ARRAY_TO_STRING(a, ',')", $pg->makeImplodeExpression('a', ','));
        $this->assertSame("REPLACE(REPLACE(REPLACE(JSON_UNQUOTE(a), ' ', ''), '[', ''), ']', '')", $my->makeImplodeExpression('a', ','));
        $this->assertSame('ARRAY_AGG(a ORDER BY id)', $pg->makeToArrayExpression('a'));
        $this->assertSame("CAST(CONCAT('[', GROUP_CONCAT(a ORDER BY id), ']') AS JSON)", $my->makeToArrayExpression('a'));
        $this->assertSame("a && STRING_TO_ARRAY(?, ',')::INTEGER[]", $pg->overlap('a', []));
        $this->assertSame("JSON_OVERLAPS(a, CAST(CONCAT('[', ?, ']') AS JSON))", $my->overlap('a', []));
        $this->assertSame('"a"', $pg->quote('a'));
        $this->assertSame('`a`', $my->quote('a'));
    }

    public function testPager() {
        $this->assertSame('Q LIMIT 10 OFFSET 20', (new Pgsql())->makePager('Q', 10, 3));
        $this->assertSame('Q LIMIT 20, 10', (new Mysql())->makePager('Q', 10, 3));
    }

    public function testOrder() {
        $columns = ['a' => 'x', 'b' => 'x', 'm' => true];
        $orders = ['a', '-b', 'm', 'nope', '?'];

        $this->assertSame('Q ORDER BY "a" ASC, "b" DESC NULLS LAST, "m__tw" ASC, RANDOM()', (new Pgsql())->makeOrder('Q', $columns, $orders));
        $this->assertSame('Q ORDER BY `a` IS NULL, `a` ASC, `b` IS NULL, `b` DESC, `m__tw` IS NULL, `m__tw` ASC, RAND()', (new Mysql())->makeOrder('Q', $columns, $orders));
        $this->assertSame('Q', (new Pgsql())->makeOrder('Q', $columns, ['nope']));
        $this->assertSame('Q', (new Mysql())->makeOrder('Q', $columns, ['nope']));
    }

    public function testSelectionPerDialect() {
        $table = $this->table();

        $this->assertSame(
            'SELECT _.id AS "id", _.title AS "title", _.qty AS "qty" FROM t_item AS _ WHERE (_.qty = ?) ORDER BY "id" ASC',
            (new Pgsql())->makeSelection($table, false, Criteria::create($table, ['qty' => 1]), true)
        );

        $this->assertSame(
            'SELECT _.title AS `title` FROM t_item AS _',
            (new Mysql())->makeSelection($table, ['title'], Criteria::create($table, []), false)
        );
    }

    public function testSelectionFormatsDateTimeAndUsesRankingByDefault() {
        $table = $this->table();
        $table->add('at', Timestamp::class);
        $table->add('seq', Ranking::class);

        $sql = (new Pgsql())->makeSelection($table, ['at'], Criteria::create($table, []), true);

        $this->assertSame('SELECT TO_CHAR(_.at, \'YYYY-MM-DD HH24:MI:SS\') AS "at", _.seq AS "seq" FROM t_item AS _ ORDER BY "seq" ASC', $sql);
    }

    public function testMultilingualAndVersionableStatements() {
        $table = new Table('t_doc');
        $table->name('Doc');
        $table->add('title', Text::class)->multilingual(true);
        $table->versionable(true);

        $pg = new Pgsql();

        $this->assertSame('SELECT _.id AS "id", _.title__tw AS "title__tw", __version__ AS "__version__" FROM t_doc AS _ ORDER BY "title__tw" ASC', $pg->makeSelection($table, false, Criteria::create($table, []), 'title'));
        $this->assertSame('INSERT INTO t_doc (id, title__tw, __version__) VALUES (?,?,1)', $pg->makeInsertion($table, false));
        $this->assertSame('UPDATE t_doc AS _ SET title__tw = ?, __version__ = __version__ + 1 WHERE (_.id = ?)', $pg->makeUpdation($table, ['title'], Criteria::create($table, ['id' => 1])));
    }

    public function testUpdateSkipsReadonlyAndDeletionUsesCriteria() {
        $table = $this->table();
        $table->title->readonly(true);

        $pg = new Pgsql();

        $this->assertSame('UPDATE t_item AS _ SET qty = ? WHERE (_.id = ?)', $pg->makeUpdation($table, ['id', 'title', 'qty'], Criteria::create($table, ['id' => 1])));
        $this->assertSame('DELETE FROM t_item AS _ WHERE (_.id = ?)', $pg->makeDeletion($table, Criteria::create($table, ['id' => 1])));
    }

    public function testPseudoColumnsAreNeverInSql() {
        $table = $this->table();
        $table->qty->pseudo(true);

        $pg = new Pgsql();

        $this->assertSame('INSERT INTO t_item (id, title) VALUES (?,?)', $pg->makeInsertion($table, false));
        $this->assertStringNotContainsString('qty', $pg->makeSelection($table, false, Criteria::create($table, []), false));
    }

    public function testCountSelectionWithoutCriteriaHasNoWhere() {
        $table = $this->table();

        $this->assertSame('SELECT COUNT(*) FROM t_item AS _', (new Pgsql())->makeCountSelection($table, Criteria::create($table, [])));
    }

    public function testAssociationJoin() {
        $table = table('BlockItem', false);
        $criteria = Criteria::create($table, ['id' => 1]);

        $table->add('block_module', 'block.module');

        $sql = (new Pgsql())->makeSelection($table, ['block_module'], $criteria, false);

        $this->assertSame(
            'SELECT _block.module AS "block_module" FROM base_block_item AS _ LEFT JOIN (SELECT _.id AS "id", _.module AS "module" FROM base_block AS _) AS _block ON (_block.id = _.block_id) WHERE (_.id = ?)',
            $sql
        );
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testCompositionCounterJoin() {
        $table = table('Page', false);
        $table->add('blocks', 'block.count');

        $sql = (new Pgsql())->makeSelection($table, ['blocks'], Criteria::create($table, []), false);

        $this->assertSame(
            'SELECT COALESCE(_block.count, 0) AS "blocks" FROM base_page AS _ LEFT JOIN (SELECT page_id, COUNT(*) AS count FROM base_block GROUP BY page_id) AS _block ON (_block.page_id = _.id)',
            $sql
        );
    }

}
