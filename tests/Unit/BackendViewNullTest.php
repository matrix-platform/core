<?php

namespace Tests\Unit;

use matrix\utility\Func;
use PHPUnit\Framework\TestCase;

class BackendViewNullResponse {

    public $json;

    public function json($data) {
        $this->json = $data;
    }

}

class BackendViewNullTable {

    public function __call($name, $args) {
        return null;
    }

    public function getColumns($names = null) {
        return [];
    }

    public function model() {
        return new class() {

            public function parents($form) {
                return [];
            }

        };
    }

}

class BackendViewNullController {

    private $response;

    public function __construct() {
        $this->response = new BackendViewNullResponse();
    }

    public function __call($name, $args) {
        return null;
    }

    public function getColumns() {
        return [];
    }

    public function menus() {
        return ['test' => ['parent' => null, 'ranking' => 100]];
    }

    public function node() {
        return 'test';
    }

    public function path() {
        return '/backend/test';
    }

    public function permitted($node) {
        return false;
    }

    public function remix($styles) {
        return $styles;
    }

    public function response() {
        return $this->response;
    }

    public function table() {
        return new BackendViewNullTable();
    }

}

class BackendViewNullTest extends TestCase {

    private $deprecations = [];

    protected function setUp(): void {
        set_error_handler(function ($level, $message, $file, $line) {
            $this->deprecations[] = "{$message} at {$file}:{$line}";

            return true;
        }, E_DEPRECATED | E_USER_DEPRECATED);
    }

    protected function tearDown(): void {
        restore_error_handler();
    }

    private static function render($view, $form, $result) {
        set_cfg("backend.{$view}-list", 'raw.php');
        set_cfg("backend.{$view}", 'raw.php');

        $controller = new BackendViewNullController();

        require APP_HOME . "view/native/backend/{$view}.php";

        return $controller->response()->json;
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testPickerPathIsAnEmptyStringWithoutNextPath() {
        $result = self::render('search', [], []);

        $this->assertSame('', $result['actions']['picker']['path']);
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testPickerPathKeepsNextPath() {
        $result = self::render('search', ['next-path' => 'order/new/{{ id }}'], []);

        $this->assertSame('order/new/{{ id }}', $result['actions']['picker']['path']);
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testListOfTableWithoutRankingRaisesNoDeprecation() {
        $result = self::render('list', [], ['data' => [], 'orders' => []]);

        $this->assertSame([], $result['controls']);
        $this->assertSame([], $this->deprecations);
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testSublistOfTableWithoutRankingRaisesNoDeprecation() {
        $result = self::render('sublist', [], ['data' => [], 'orders' => []]);

        $this->assertSame([], $result['controls']);
        $this->assertSame([], $this->deprecations);
    }

    public function testMenuTreeWithRootMenusRaisesNoDeprecation() {
        $nodes = Func::menu_tree([
            'system' => ['parent' => null, 'ranking' => 100],
            'user' => ['parent' => 'system', 'ranking' => 200],
            'hidden' => ['parent' => 'system'],
        ]);

        $this->assertSame(['system'], array_keys($nodes));
        $this->assertSame(['user'], array_keys($nodes['system']['nodes']));
        $this->assertSame([], $this->deprecations);
    }

    /** PHP 8.5 起，以 null 當陣列鍵查詢會產生棄用訊息。 */
    public function testPermissionTreeWithRootMenusRaisesNoDeprecation() {
        $controller = new class() {

            use \matrix\web\backend\authority\PermissionTree;

            public function menus() {
                return ['shop' => ['parent' => null, 'ranking' => 100], 'order' => ['parent' => 'shop', 'ranking' => 100, 'group' => true, 'tag' => 'query']];
            }

            public function table() {
                return $this;
            }

            public function name() {
                return 'Group';
            }

        };

        $nodes = $controller->remix([])[0]['column']['options'];

        $this->assertSame(['shop'], array_keys($nodes));
        $this->assertSame(['order'], array_keys($nodes['shop']['nodes']));
        $this->assertSame([], $this->deprecations);
    }

    public function testI18nWithoutTokenRaisesNoDeprecation() {
        $this->assertSame('{}', i18n(null));
        $this->assertSame('預設', i18n(null, '預設'));
        $this->assertSame([], $this->deprecations);
    }

}
