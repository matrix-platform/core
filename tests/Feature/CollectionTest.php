<?php

namespace Tests\Feature;

use Tests\Support\DatabaseTestCase;

class CollectionTest extends DatabaseTestCase {

    private $ids = [];

    protected function setUp(): void {
        parent::setUp();

        model('Menu')->enableFilter(false);

        foreach ([['a', 'x'], ['b', 'x'], ['c', 'y']] as [$title, $url]) {
            $this->ids[$title] = model('Menu')->insert(['title' => $title, 'url' => $url])['id'];
        }
    }

    private function filter($conditions = null) {
        return table('Menu')->filter($conditions);
    }

    public function testFilterByArrayCriterionAndId() {
        $this->assertSame(2, (int) $this->filter(['url' => 'x'])->count());
        $this->assertSame(['b'], $this->filter(['url' => 'x'])->filter(table('Menu')->title->equal('b'))->pluck('title'));
        $this->assertSame('c', $this->filter($this->ids['c'])->get()['title']);
        $this->assertSame(3, (int) $this->filter()->count());
    }

    public function testGetReturnsNullUnlessSingle() {
        $this->assertNull($this->filter(['url' => 'x'])->get());
        $this->assertNull($this->filter(['url' => 'none'])->get());
    }

    public function testListMapGroupPluck() {
        $this->assertSame(['c', 'b', 'a'], array_column($this->filter()->list(false, '-title'), 'title'));
        $this->assertSame(['a', 'b'], array_keys($this->filter(['url' => 'x'])->map('title')));
        $this->assertSame(['x' => 2, 'y' => 1], array_map('count', $this->filter()->group('url')));
        $this->assertSame(['b'], $this->filter()->pluck('title', 'title', 1, 2));
    }

    public function testUpdateAllMatchingAndNeverChangesId() {
        $result = $this->filter(['url' => 'x'])->update(['url' => 'z', 'id' => 1]);

        $this->assertCount(2, $result);
        $this->assertSame([$this->ids['a'], $this->ids['b']], $this->filter(['url' => 'z'])->pluck('id'));
        $this->assertSame(1, (int) $this->filter(['url' => 'y'])->count());
    }

    public function testUpdateOneOnlyWhenSingle() {
        $this->assertNull($this->filter(['url' => 'x'])->updateOne(['url' => 'no']));
        $this->assertSame('one', $this->filter($this->ids['c'])->updateOne(['url' => 'one', 'id' => 1])['url']);
        $this->assertSame(0, (int) $this->filter(['url' => 'no'])->count());
        $this->assertSame($this->ids['c'], $this->filter(['url' => 'one'])->get()['id']);
    }

    public function testDeleteOneAndDelete() {
        $this->assertNull($this->filter(['url' => 'x'])->deleteOne());
        $this->assertSame(3, (int) $this->filter()->count());
        $this->assertSame('c', $this->filter(['url' => 'y'])->deleteOne()['title']);
        $this->assertCount(2, $this->filter(['url' => 'x'])->delete());
        $this->assertSame(0, (int) $this->filter()->count());
    }

    public function testIncrease() {
        $block = model('Block')->enableFilter(false)->insert(['page_id' => 1, 'module' => 'text', 'title' => 't', 'padding_top' => 1.5]);

        table('Block')->filter($block['id'])->increase('padding_top', 2);

        $this->assertEquals(3.5, model('Block')->get($block['id'])['padding_top']);
    }

    public function testTableInsertShortcut() {
        $row = table('Menu')->insert(['title' => 'd']);

        $this->assertSame('d', $this->filter($row['id'])->get()['title']);
    }

}
