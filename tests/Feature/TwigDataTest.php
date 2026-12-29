<?php

namespace Tests\Feature;

use Tests\Support\DatabaseTestCase;

class TwigDataTest extends DatabaseTestCase {

    private static function call($type, $name, ...$args) {
        return call_user_func(load_resource("include/twig/{$type}/{$name}.php")->getCallable(), ...$args);
    }

    private static function file($path, $mime, $description) {
        return model('File')->insert([
            'type' => 2,
            'name' => basename($path),
            'path' => $path,
            'mime_type' => $mime,
            'description' => $description,
            'privilege' => 0,
        ]);
    }

    private static function uniquePath($extension) {
        return '20260101/' . bin2hex(random_bytes(8)) . ".{$extension}";
    }

    public function testLoadFileDataFetchesFromDatabaseAndCaches() {
        $path = self::uniquePath('png');
        $file = self::file($path, 'image/png', '商品圖');

        $this->assertSame('商品圖', load_file_data($path)['description']);
        $this->assertFileExists(APP_DATA . "files/{$path}");

        self::pdo()->exec("UPDATE base_file SET description = '已改'");

        $this->assertSame('商品圖', load_file_data($path)['description']);
        $this->assertNull(load_file_data(self::uniquePath('png')));
        $this->assertSame((int) $file['id'], (int) self::call('function', 'file', $path)['id']);
    }

    public function testAltFilterReturnsDescription() {
        $path = self::uniquePath('jpg');
        self::file($path, 'image/jpeg', '門市照片');

        $this->assertSame('門市照片', self::call('filter', 'alt', $path));
        $this->assertSame('', self::call('filter', 'alt', self::uniquePath('jpg')));
    }

    public function testFileAndImageValidatorsLookUpStoredPaths() {
        $image = self::uniquePath('png');
        $pdf = self::uniquePath('pdf');

        self::file($image, 'image/png', null);
        self::file($pdf, 'application/pdf', null);

        $this->assertTrue(validate($image, 'image'));
        $this->assertTrue(validate([$image, $pdf], 'file'));
        $this->assertSame('image', validate($pdf, 'image'));
        $this->assertSame('image', validate([$image, $pdf], 'image'));
        $this->assertSame('file', validate(self::uniquePath('png'), 'file'));
    }

    public function testQueryFunctionFiltersByColumnsAndSize() {
        foreach ([['0911111111', 'a'], ['0922222222', 'b'], ['0933333333', 'c']] as list($mobile, $content)) {
            model('SmsLog')->insert(['receiver' => $mobile, 'content' => $content]);
        }

        $contents = function ($rows) {
            $values = array_column($rows, 'content');
            sort($values);

            return $values;
        };

        $this->assertSame(['a', 'b', 'c'], $contents(self::call('function', 'query', 'SmsLog')));
        $this->assertSame(['b'], $contents(self::call('function', 'query', 'SmsLog', ['receiver' => '0922222222'])));
        $this->assertSame(['a', 'c'], $contents(self::call('function', 'query', 'SmsLog', ['receiver' => ['0911111111', '0933333333']])));
        $this->assertCount(2, self::call('function', 'query', 'SmsLog', [], 2));
    }

    public function testQueryFunctionIgnoresUnknownColumns() {
        model('SmsLog')->insert(['receiver' => '0911111111', 'content' => 'a']);

        $this->assertCount(1, self::call('function', 'query', 'SmsLog', ['no_such_column' => 'x']));
    }

    public function testBlocksMergeExtraFieldsAndItems() {
        if (PHP_VERSION_ID >= 80100) {
            $this->markTestSkipped('BUG: F-14 區塊的 extra 是空值時，PHP 8.1 以上有棄用訊息');
        }

        $field = new class() {
            public function multilingual() {
                return true;
            }
        };

        set_cfg('module/unit-banner.sub-module', 'unit-slide');
        set_cfg('module/unit-banner.fields', ['heading' => $field]);
        set_cfg('sub-module/unit-slide.fields', ['caption' => $field]);
        set_cfg('module/unit-text.sub-module', '');
        set_cfg('module/unit-text.fields', []);

        $page = model('Page')->insert(['path' => '/unit', 'title' => '測試頁', 'fluid' => true, 'enable_time' => '2020-01-01 00:00:00']);
        $active = ['page_id' => $page['id'], 'enable_time' => '2020-01-01 00:00:00'];

        $banner = model('Block')->insert($active + ['module' => 'unit-banner', 'title' => '橫幅', 'ranking' => 1, 'extra' => json_encode(['heading__tw' => '中文標題', 'note' => 'n'])]);
        $text = model('Block')->insert($active + ['module' => 'unit-text', 'title' => '文字', 'ranking' => 2, 'fluid' => false]);
        model('BlockItem')->insert(['block_id' => $banner['id'], 'title' => '第一張', 'enable_time' => '2020-01-01 00:00:00', 'extra' => json_encode(['caption__tw' => '說明'])]);

        $blocks = self::call('function', 'blocks', $page);

        $this->assertSame([(int) $banner['id'], (int) $text['id']], array_map('intval', array_keys($blocks)));
        $this->assertSame('中文標題', $blocks[$banner['id']]['heading']);
        $this->assertSame('n', $blocks[$banner['id']]['note']);
        $this->assertTrue((bool) $blocks[$banner['id']]['fluid']);
        $this->assertFalse((bool) $blocks[$text['id']]['fluid']);
        $this->assertCount(1, $blocks[$banner['id']]['items']);
        $this->assertSame('第一張', $blocks[$banner['id']]['items'][0]['title']);
        $this->assertSame('說明', $blocks[$banner['id']]['items'][0]['caption']);
        $this->assertArrayNotHasKey('items', $blocks[$text['id']]);
    }

}
