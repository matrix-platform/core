<?php

namespace Tests\Unit;

use matrix\utility\ValueObject;
use matrix\view\twig\I18nText;
use PHPUnit\Framework\TestCase;
use Twig\Markup;

class TwigExtensionTest extends TestCase {

    private static function call($type, $name, ...$args) {
        return call_user_func(load_resource("include/twig/{$type}/{$name}.php")->getCallable(), ...$args);
    }

    public function testBuildAppendsAndRemovesQueryParameters() {
        $this->assertSame('/list', self::call('function', 'build', '/list', []));
        $this->assertSame('/list?q=a+b&page=2', self::call('function', 'build', '/list', ['q' => 'a b', 'page' => 1], ['page' => 2]));
        $this->assertSame('/list?page=3', self::call('function', 'build', '/list', ['q' => 'x', 'page' => 3], ['q' => null]));
        $this->assertSame('/list?b=2', self::call('function', 'build', '/list', ['a' => 1, 'b' => 2], null, ['a', 'missing']));
        $this->assertSame('/list', self::call('function', 'build', '/list', ['a' => 1], null, ['a']));
    }

    public function testStringFormatsEveryType() {
        $cases = [
            [null, null], [['a', 'b'], 'a,b'], ['s', 's'], [12, '12'], [true, 'true'], [false, 'false'],
            [1.5, '1.5'], [2.0, '2'], [100.0, '100'], [0.000001, '0.000001'], [-3.25, '-3.25'],
        ];

        foreach ($cases as list($value, $expected)) {
            $this->assertSame($expected, self::call('function', 'string', $value), var_export($value, true));
        }
    }

    public function testStyleBuildsDeclarations() {
        $style = self::call('function', 'style', ['backgroundImage' => '/a.png', 'paddingTop' => '1rem', 'color' => '', 'zIndex' => 0]);

        $this->assertInstanceOf(Markup::class, $style);
        $this->assertSame('background-image:url(/a.png);padding-top:1rem;z-index:0', (string) $style);
        $this->assertSame('.x { color:red }', (string) self::call('function', 'style', ['color' => 'red'], '.x'));
        $this->assertSame('', (string) self::call('function', 'style', []));
    }

    public function testStyleCannotBreakOutOfAttribute() {
        $style = (string) self::call('function', 'style', ['color' => 'red" onmouseover="x']);

        $this->assertStringNotContainsString('"', $style);
    }

    public function testStyleCannotBreakOutOfStyleBlock() {
        $style = (string) self::call('function', 'style', ['color' => 'red}</style><script>'], '.x');

        $this->assertSame('.x { color:red/style>script> }', $style);
        $this->assertStringNotContainsString('/*', (string) self::call('function', 'style', ['color' => 'red/<*//**'], '.x'));
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testTranslationFunctions() {
        set_i18n('lang.hello', '哈囉 {{ name }}');
        set_i18n('lang.<k>', '內容');

        $this->assertSame('哈囉 小明', (string) self::call('function', 't', 'hello', ['name' => '小明']));
        $this->assertSame('<i18n-text data-key="hello">哈囉 小明</i18n-text>', (string) self::call('function', 'tm', 'hello', ['name' => '小明']));
        $this->assertSame('<i18n-text data-key="&lt;k&gt;">內容</i18n-text>', (string) self::call('function', 'tm', '<k>'));
        $this->assertSame('not-translated', (string) self::call('function', 't', 'not-translated'));
        $this->assertInstanceOf(I18nText::class, self::call('function', 't', 'hello'));
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testLabelWrapsTranslationForInlineEditing() {
        set_i18n('lang.count', '共 {{ n }} 筆');

        $this->assertSame('<span data-edit="lang.count">共 3 筆</span>', (string) self::call('function', 'label', 'lang.count', null, ['n' => 3]));
        $this->assertSame('<span data-edit="lang.none">預設</span>', (string) self::call('function', 'label', 'lang.none', '預設'));
    }

    public function testSimpleFunctionsDelegate() {
        $this->assertSame('Y-m-d', self::call('function', 'cfg', 'system.date'));
        $this->assertSame('預設', self::call('function', 'i18n', 'unit.no-such-key', '預設'));
        $this->assertNull(self::call('function', 'file', '../x'));
        $this->assertSame('a', self::call('filter', 'base64_urldecode', self::call('filter', 'base64_urlencode', 'a')));
        $this->assertSame('一十二', self::call('filter', 'chinese', 12));
    }

    public function testFileFilterPrefixesStoredPaths() {
        $this->assertSame('/files/2026/a.png', self::call('filter', 'file', '2026/a.png'));
        $this->assertSame('data:image/png;base64,AA==', self::call('filter', 'file', 'data:image/png;base64,AA=='));
        $this->assertNull(self::call('filter', 'file', null));
        $this->assertSame('', self::call('filter', 'file', ''));
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testImgFilterWithoutOptimizationPointsAtImageController() {
        set_cfg('system.image-optimization', false);

        $this->assertSame('/images/320/0/' . base64_urlencode('2026/a.png'), self::call('filter', 'img', '2026/a.png', 320));
        $this->assertSame('data:x', self::call('filter', 'img', 'data:x'));
        $this->assertNull(self::call('filter', 'img', null));
    }

    public function testImgFilterWithOptimizationKeepsUnknownFile() {
        $this->assertSame('data:x', self::call('filter', 'img', 'data:x'));

        if (!is_dir(APP_DATA . 'files')) {
            mkdir(APP_DATA . 'files', 0700, true);
        }

        file_put_contents(APP_DATA . 'files/doc.pdf', json_encode(['path' => 'doc.pdf', 'mime_type' => 'application/pdf']));

        $this->assertSame('/files/doc.pdf', self::call('filter', 'img', 'doc.pdf'));
    }

    public function testAltFilterWithoutImageIsEmpty() {
        $this->assertSame('', self::call('filter', 'alt', null));
        $this->assertSame('', self::call('filter', 'alt', 'data:image/png;base64,AA=='));
    }

    public function testYoutubeBuildsEmbedUrl() {
        foreach (['https://www.youtube.com/watch?v=abc123&t=5s', 'https://youtu.be/abc123', 'https://youtu.be/abc123?si=zz'] as $url) {
            $this->assertSame('https://www.youtube.com/embed/abc123', self::call('filter', 'youtube', $url), $url);
        }
    }

    public function testYoutubeAcceptsPathStyleUrls() {
        foreach (['embed', 'shorts', 'live', 'v'] as $type) {
            $url = "https://www.youtube.com/{$type}/abc123";

            $this->assertSame('https://www.youtube.com/embed/abc123', self::call('filter', 'youtube', $url), $url);
        }
    }

    public function testValueObjectStoresFallsBackToDefaultsAndDecorated() {
        $inner = new class() {
            use ValueObject;

            public function __construct() {
                $this->values = ['label' => '內層', 'only-inner' => 1, 'title' => '內層標題'];
            }
        };

        $object = new class($inner) {
            use ValueObject;

            protected static $defaults = ['heading' => 'title'];

            public function __construct($decorated) {
                $this->decorated = $decorated;
                $this->values = [];
            }
        };

        $this->assertSame('內層', $object->label());
        $this->assertSame('內層標題', $object->heading());

        $this->assertSame($object, $object->title('外層'));
        $this->assertSame('外層', $object->heading());

        $object->range(1, 2);
        $this->assertSame([1, 2], $object->range());

        $object->title(null);
        $this->assertSame('內層標題', $object->title());

        $object->computed(function ($self) {
            return $self->label() . '!';
        });
        $this->assertSame('內層!', $object->computed());

        $object->flag(false);
        $this->assertFalse($object->flag());
    }

    public function testValueObjectWithoutDecoratedReturnsNull() {
        $object = new class() {
            use ValueObject;

            public function __construct() {
                $this->values = [];
            }
        };

        $this->assertNull($object->anything());
    }

    public function testRenderedLabelCannotProduceScripts() {
        $label = load_resource('include/twig/function/label.php')->getCallable();
        $templates = [
            '{{ "\x3cimg src=x onerror=alert(1)\x3e" }}',
            '{{ name|raw }}',
            '{% autoescape false %}{{ name }}{% endautoescape %}',
        ];

        foreach ($templates as $template) {
            set_i18n('label.probe', $template);

            $html = (string) $label('label.probe', null, ['name' => '<img src=x onerror=alert(1)>']);

            $this->assertStringNotContainsString('onerror', $html, $template);
        }

        set_i18n('label.probe', '共 {{ count }} 筆 <b>{{ name }}</b>');
        $this->assertSame('<span data-edit="label.probe">共 3 筆 <b>A&amp;B</b></span>', (string) $label('label.probe', null, ['count' => 3, 'name' => 'A&B']));
    }

}
