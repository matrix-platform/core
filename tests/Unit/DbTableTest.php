<?php

namespace Tests\Unit;

use matrix\db\column\Text;
use matrix\db\Table;
use PHPUnit\Framework\TestCase;

class DbTableTest extends TestCase {

    private function table() {
        $table = new Table('t_x');
        $table->name('X');
        $table->add('title', Text::class);

        return $table;
    }

    public function testColumnAccess() {
        $table = $this->table();

        $this->assertTrue(isset($table->title));
        $this->assertFalse(isset($table->nope));
        $this->assertSame(['id', 'title'], array_keys($table->getColumns()));
        $this->assertSame(['id', 'title'], array_keys($table->getColumns(false)));
        $this->assertSame(['title'], array_keys($table->getColumns(['title', 'nope'])));
        $this->assertSame(['alias'], array_keys($table->getColumns(['alias' => 'title'])));
        $this->assertSame(['id', 'title'], array_keys($table->getColumns(['id'], ['?', '-title'])));
    }

    /**
     * @dataProvider invalidOperations
     */
    public function testInvalidOperationsThrow($operation, $message) {
        $this->expectExceptionMessage($message);

        $operation($this->table());
    }

    public function invalidOperations() {
        return [
            [function ($t) { $t->nope; }, 'Column `X`.`nope` not found.'],
            [function ($t) { $t->title = 1; }, 'Unsupported operation.'],
            [function ($t) { unset($t->title); }, 'Unsupported operation.'],
            [function ($t) { $t->add('title', Text::class); }, 'Column `X`.`title` exists.'],
            [function ($t) { $t->getRelation('nope'); }, 'Relation `nope` of `X` not found.'],
            [function ($t) { $t->id->composite('a', 'Menu'); $t->id->composite('a', 'Menu'); }, 'Relation `a` of `X` exists.'],
            [function ($t) { $t->id->composite('a', 'Menu', false, 'parent_id'); $t->add('n', 'a.sum'); }, 'Unsupported $typeName `a.sum`.'],
        ];
    }

    public function testParentRelation() {
        $item = table('BlockItem');

        $this->assertSame(table('Block'), $item->parent());
        $this->assertSame('block_id', $item->getParentRelation()['column']->name());
        $this->assertSame('block', $item->getParentRelation(table('Block'))['alias']);
        $this->assertNull($item->getParentRelation(table('Page')));
        $this->assertNull(table('Page')->parent());
        $this->assertTrue($item->block_id->readonly());
        $this->assertTrue($item->block_id->invisible());
    }

    public function testCompositionResolvesReverseColumn() {
        $relation = table('Page')->getComposition(table('Block'));

        $this->assertSame('page_id', $relation['target']->name());
        $this->assertNull(table('Page')->getComposition(table('Menu')));
    }

    public function testSelfReferencingRelation() {
        $relation = table('Menu')->getRelation('parent');

        $this->assertTrue($relation['self-referencing']);
        $this->assertSame(table('Menu'), $relation['foreign']);
    }

    public function testTwoParentRelationsMeanNoSingleParent() {
        $table = $this->table();
        $table->add('page_id', Text::class)->associate('page', 'Page', true);
        $table->add('menu_id', Text::class)->associate('menu', 'Menu', true);

        $this->assertNull($table->parent());
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testUncachedTableResolvesCompositionAfterCachedOne() {
        table('Page')->getRelation('block');

        $this->assertSame('page_id', table('Page', false)->getRelation('block')['target']->name());
    }

}
