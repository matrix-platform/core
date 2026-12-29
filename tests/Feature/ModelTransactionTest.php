<?php

namespace Tests\Feature;

use matrix\db\Connection;
use matrix\db\Model;
use Tests\Support\DatabaseTestCase;

class ModelTransactionTest extends DatabaseTestCase {

    private $db;
    private $model;

    protected function setUp(): void {
        parent::setUp();

        $this->db = new Connection(DB_NAME, DB_USER, DB_PASSWORD);
        $this->model = new Model($this->db, table('Group'));
    }

    protected function tearDown(): void {
        if ($this->db) {
            $this->db->rollback();
        }

        $this->db = $this->model = null;
    }

    private function storedRows() {
        return (int) self::pdo()->query('SELECT COUNT(*) FROM base_group')->fetchColumn();
    }

    private function externalRename($id, $title) {
        self::pdo()->prepare('UPDATE base_group SET title = ? WHERE id = ?')->execute([$title, $id]);
    }

    public function testCommitMakesRowsVisible() {
        $this->db->begin();
        $this->model->insert(['title' => 'a']);

        $this->assertSame(0, $this->storedRows());

        $this->db->commit();

        $this->assertSame(1, $this->storedRows());
    }

    public function testRollbackDiscardsRows() {
        $this->model->count();
        $this->db->begin();
        $this->model->insert(['title' => 'a']);
        $this->db->rollback();

        $this->assertSame(0, $this->storedRows());
        $this->assertSame(0, (int) $this->model->count());
    }

    public function testGetIsCachedOnlyInsideTransaction() {
        $id = $this->model->insert(['title' => 'a'])['id'];

        $this->db->begin();

        $this->assertTrue($this->db->cacheable());
        $this->assertSame('a', $this->model->get($id)['title']);

        $this->externalRename($id, 'b');

        $this->assertSame('a', $this->model->get($id)['title']);

        $this->db->commit();

        $this->assertFalse($this->db->cacheable());
        $this->assertSame('b', $this->model->get($id)['title']);

        $this->externalRename($id, 'c');
        $this->db->begin();

        $this->assertSame('c', $this->model->get($id)['title']);
    }

    public function testUpdateAndDeleteInvalidateCache() {
        $this->db->begin();

        $id = $this->model->insert(['title' => 'a'])['id'];
        $this->model->get($id);

        $this->model->update(['id' => $id, 'title' => 'b']);

        $this->assertSame('b', $this->model->get($id)['title']);

        $this->model->delete($id);

        $this->assertNull($this->model->get($id));
    }

    public function testUncacheableTableAlwaysReadsDatabase() {
        $model = new Model($this->db, table('Group', false)->cacheable(false));

        $this->db->begin();
        $id = $model->insert(['title' => 'a'])['id'];
        $model->get($id);
        $model->enableFilter(false);
        $this->db->prepare('UPDATE base_group SET title = ?')->execute(['b']);

        $this->assertSame('b', $model->get($id)['title']);
    }

    public function testSequenceNextAndReset() {
        $first = $this->db->next('base_manipulation');

        $this->assertSame($first + 1, $this->db->next('base_manipulation'));

        $this->db->reset('base_manipulation');

        $this->assertSame(1, $this->db->next('base_manipulation'));
    }

}
