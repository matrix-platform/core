<?php

namespace Tests\Feature;

use matrix\db\column\Text;
use Tests\Support\BackendTestCase;

/**
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class BackendPageBlockTest extends BackendTestCase {

    private $page;

    protected function setUp(): void {
        parent::setUp();

        set_i18n('options/block-module.hero', 'Hero');
        set_i18n('options/block-module.plain', 'Plain');

        set_cfg('module/hero.fields', [
            'title' => new Text(['name' => 'title', 'formStyle' => 'text']),
            'heading' => new Text(['name' => 'heading', 'formStyle' => 'text', 'required' => true, 'default' => 'Hello']),
            'align' => new Text(['name' => 'align', 'formStyle' => 'text', 'options' => ['left' => ['title' => 'L'], 'right' => ['title' => 'R']]]),
        ]);
        set_cfg('module/hero.sub-module', 'slide');
        set_cfg('module/hero.excludes', ['fluid']);

        set_cfg('module/plain.fields', []);
        set_cfg('module/plain.sub-module', '');
        set_cfg('module/plain.excludes', []);

        set_cfg('sub-module/slide.fields', [
            'title' => new Text(['name' => 'title', 'formStyle' => 'text']),
            'caption' => new Text(['name' => 'caption', 'formStyle' => 'text', 'required' => true, 'default' => 'Caption']),
        ]);
        set_cfg('sub-module/slide.excludes', []);

        $this->page = $this->seed('Page', ['path' => '/home', 'title' => 'Home']);
    }

    private function block($module = 'hero', array $data = []) {
        return $this->seed('Block', $data + ['page_id' => $this->page['id'], 'module' => $module, 'title' => 'Block', 'extra' => '{"heading":"Old"}']);
    }

    private function insertPath() {
        return "/backend/page/{$this->page['id']}/block/insert";
    }

    public function testBlockInsertPacksModuleFieldsIntoExtra() {
        $this->actingAs(1);

        $json = $this->send($this->insertPath(), ['module' => 'hero', 'title' => 'Top', 'heading' => 'Welcome', 'align' => 'left', 'unknown' => 'x'])->json();

        $this->assertTrue($json['success']);

        $row = $this->row('SELECT * FROM base_block');

        $this->assertSame($this->page['id'], (int) $row['page_id']);
        $this->assertSame('Top', $row['title']);
        $this->assertSame(['heading' => 'Welcome', 'align' => 'left'], json_decode($row['extra'], true));
    }

    public function testBlockInsertValidatesModuleFields() {
        $this->actingAs(1);

        $json = $this->send($this->insertPath(), ['module' => 'hero', 'title' => 'Top'])->json();

        $this->assertSame(['heading:required'], $this->errors($json));
        $this->assertSame(0, (int) $this->value('SELECT COUNT(*) FROM base_block'));
    }

    public function testBlockInsertRejectsMissingPage() {
        $this->actingAs(1);

        $json = $this->send('/backend/page/999/block/insert', ['module' => 'plain', 'title' => 'Top'])->json();

        $this->assertSame(['page_id:not-found'], $this->errors($json));
        $this->assertSame(0, (int) $this->value('SELECT COUNT(*) FROM base_block'));
    }

    public function testBlockInsertRejectsUnknownModuleBeforeLoadingIt() {
        $this->actingAs(1);

        // 設定存在但不在選項內：有載入的話，會多出必填欄位的錯誤
        set_cfg('module/hidden.fields', ['secret' => new Text(['name' => 'secret', 'formStyle' => 'text', 'required' => true])]);

        foreach (['hidden', '../nope'] as $module) {
            $json = $this->send($this->insertPath(), ['module' => $module, 'title' => 'Top'])->json();

            $this->assertSame(['module:not-found'], $this->errors($json), $module);
        }

        $this->assertSame(0, (int) $this->value('SELECT COUNT(*) FROM base_block'));
    }

    public function testBlockUpdateRepacksExtraAndKeepsModuleAndPage() {
        $this->actingAs(1);
        $block = $this->block();
        $other = $this->seed('Page', ['path' => '/other', 'title' => 'Other']);

        $json = $this->send("/backend/page/block/update/{$block['id']}", ['module' => 'plain', 'page_id' => (string) $other['id'], 'title' => 'New', 'heading' => 'Changed'])->json();

        $this->assertTrue($json['success']);

        $row = $this->row('SELECT * FROM base_block');

        $this->assertSame('hero', $row['module']);
        $this->assertSame($this->page['id'], (int) $row['page_id']);
        $this->assertSame('New', $row['title']);
        $this->assertSame(['heading' => 'Changed'], json_decode($row['extra'], true));
    }

    public function testBlockContentMergesExtra() {
        $this->actingAs(1);
        $block = $this->block();

        $data = $this->send("/backend/page/block/{$block['id']}")->json()['data'];

        $this->assertSame('Old', $data['heading']);
        $this->assertSame('Block', $data['title']);
    }

    public function testBlockAndItemWithoutExtraOpen() {
        $this->actingAs(1);
        $block = $this->block('hero', ['extra' => null]);
        $item = $this->seed('BlockItem', ['block_id' => $block['id'], 'title' => 'Slide', 'extra' => null]);

        $this->assertSame('Block', $this->send("/backend/page/block/{$block['id']}")->json()['data']['title']);
        $this->assertSame('Slide', $this->send("/backend/page/block/item/{$item['id']}")->json()['data']['title']);
    }

    public function testBlockFormAddsModuleFieldsAndDropsExcluded() {
        $this->actingAs(1);
        $controller = $this->route("/backend/page/block/{$this->block()['id']}");
        $controller->prefix('module/hero')->module(load_cfg('module/hero'));

        $styles = $controller->remix(array_map(function ($name) {
            return ['name' => $name];
        }, ['module', 'fluid', 'a', 'b', 'c']));

        $this->assertSame(['module', 'title', 'heading', 'align', 'a', 'b', 'c'], array_column($styles, 'name'));

        $fields = array_column($styles, null, 'name');

        $this->assertTrue($fields['heading']['required']);
        $this->assertSame('radio', $fields['align']['type']);
    }

    public function testPrepareRedirectsToModuleForm() {
        $this->actingAs(1);

        $json = $this->send("/backend/page/{$this->page['id']}/block/prepare", ['module' => 'hero', 'r' => '5'])->json();

        $this->assertSame("page/{$this->page['id']}/block/new/hero?r=5", $json['path']);
        $this->assertSame(0, (int) $this->value('SELECT COUNT(*) FROM base_block'));
    }

    public function testNewBlockFormUsesModuleDefaults() {
        $this->actingAs(1);

        $data = $this->send("/backend/page/{$this->page['id']}/block/new/hero")->json()['data'];

        $this->assertSame('hero', $data['module']);
        $this->assertSame('Hello', $data['heading']);
    }

    public function testBlockItemInsertAndUpdate() {
        $this->actingAs(1);
        $block = $this->block();
        $other = $this->block('plain');

        $json = $this->send("/backend/page/block/{$block['id']}/item/insert", ['title' => 'Slide', 'caption' => 'First'])->json();

        $this->assertTrue($json['success']);
        $this->assertSame(['caption' => 'First'], json_decode($this->value('SELECT extra FROM base_block_item'), true));

        $this->send("/backend/page/block/item/update/{$json['data']['id']}", ['title' => 'Slide 2', 'caption' => 'Second', 'block_id' => (string) $other['id']]);

        $row = $this->row('SELECT * FROM base_block_item');

        $this->assertSame('Slide 2', $row['title']);
        $this->assertSame($block['id'], (int) $row['block_id']);
        $this->assertSame(['caption' => 'Second'], json_decode($row['extra'], true));
    }

    public function testBlockItemUpdateValidationKeepsRow() {
        $this->actingAs(1);
        $block = $this->block();
        $item = $this->seed('BlockItem', ['block_id' => $block['id'], 'title' => 'Slide', 'extra' => '{"caption":"Keep"}']);

        $json = $this->send("/backend/page/block/item/update/{$item['id']}", ['title' => 'Changed'])->json();

        $this->assertSame(['caption:required'], $this->errors($json));
        $this->assertSame('Slide', $this->value('SELECT title FROM base_block_item'));
    }

    public function testBlockItemContentAndNewForm() {
        $this->actingAs(1);
        $block = $this->block();
        $item = $this->seed('BlockItem', ['block_id' => $block['id'], 'extra' => '{"caption":"Seen"}']);

        $this->assertSame('Seen', $this->send("/backend/page/block/item/{$item['id']}")->json()['data']['caption']);
        $this->assertSame('Caption', $this->send("/backend/page/block/{$block['id']}/item/new")->json()['data']['caption']);
    }

    public function testBlockListShowsItemCountOnlyWithSubModule() {
        $this->actingAs(1);
        $hero = $this->block('hero');
        $this->block('plain');
        $this->seed('BlockItem', ['block_id' => $hero['id']]);

        $rows = array_column($this->send("/backend/page/{$this->page['id']}/block")->json()['data'], null, 'module');

        $this->assertSame(1, (int) $rows['hero']['item_count']);
        $this->assertArrayNotHasKey('item_count', $rows['plain']);
    }

    public function testDeletingPageCascadesToBlocksAndItems() {
        $this->actingAs(1);
        $this->seed('BlockItem', ['block_id' => $this->block()['id']]);

        $other = $this->seed('Page', ['path' => '/other', 'title' => 'Other']);
        $kept = $this->seed('Block', ['page_id' => $other['id'], 'module' => 'plain', 'title' => 'Kept']);

        $this->send("/backend/page/delete/{$this->page['id']}", ['confirm' => '1']);

        $this->assertSame('Kept', $this->value("SELECT string_agg(title, ',') FROM base_block"));
        $this->assertSame(0, (int) $this->value('SELECT COUNT(*) FROM base_block_item'));
        $this->assertSame($kept['id'], (int) $this->value('SELECT id FROM base_block'));
    }

    public function testBlockWritesNeedBlockPermission() {
        $this->actingAs(self::STAFF, ['page:insert', 'page:update']);

        $response = $this->send($this->insertPath(), ['module' => 'plain', 'title' => 'Top']);

        $this->assertSame(403, $response->status());
        $this->assertSame(0, (int) $this->value('SELECT COUNT(*) FROM base_block'));
    }

}
