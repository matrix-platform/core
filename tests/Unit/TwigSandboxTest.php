<?php

namespace Tests\Unit;

use DateTime;
use PHPUnit\Framework\TestCase;
use Throwable;
use Twig\Environment;
use Twig\Error\Error;
use Twig\Error\RuntimeError;
use Twig\Error\SyntaxError;
use Twig\Extension\StringLoaderExtension;
use Twig\Loader\ArrayLoader;
use Twig\Markup;
use Twig\Sandbox\SecurityError;

class TwigSandboxSecret {

    public $secret = 'S3CRET';

    public function secret() {
        return 'S3CRET';
    }

    public function getSecret() {
        return 'S3CRET';
    }

    public function __toString() {
        return 'STR';
    }

}

class TwigSandboxTest extends TestCase {

    private static function isUndefinedSelfMacro($e) {
        return $e instanceof RuntimeError && preg_match('/^Macro "[^"]+" is not defined/', $e->getRawMessage());
    }

    private function blocked($template, $data = []) {
        try {
            $output = render($template, $data);
        } catch (SecurityError $e) {
            return $e;
        } catch (RuntimeError $e) {
            if (self::isUndefinedSelfMacro($e)) {
                return $e;
            }

            throw $e;
        }

        $this->fail("not blocked: {$template} => {$output}");
    }

    public function testMailAndSmsTemplatesStillRender() {
        $cases = [
            ['共 {{ count }} 筆資料{% if max > 1 %}，第 {{ page|raw }} 頁{% endif %}', ['count' => 5, 'max' => 2, 'page' => '<b>1</b>'], '共 5 筆資料，第 <b>1</b> 頁'],
            ['註冊驗證碼: {{ code }}', ['code' => '012345'], '註冊驗證碼: 012345'],
            ['http://x/?u={{ key }}&b={{ text|url_encode }}', ['key' => 'k', 'text' => '驗證 1'], 'http://x/?u=k&b=%E9%A9%97%E8%AD%89%201'],
            ['menu/{{ id }}/item', ['id' => 42], 'menu/42/item'],
            ['當前點數 {{ current }} 低於安全值 {{ safe }}，請儘速充值。', ['current' => 7, 'safe' => 30], '當前點數 7 低於安全值 30，請儘速充值。'],
            ['{{ name }}', ['name' => '<script>'], '&lt;script&gt;'],
            ['{% autoescape false %}{{ name }}{% endautoescape %}', ['name' => '<i>'], '<i>'],
            ['{% verbatim %}{{ x }}{% endverbatim %}', [], '{{ x }}'],
            ['{% set a = 3 %}{% with {b: 4} %}{{ a + b }}{% endwith %}', [], '7'],
            ['{% apply upper %}hi {{ n }}{% endapply %}', ['n' => 'x'], 'HI X'],
            ['{% for i in items %}{{ i.name|upper }}{{ not loop.last ? "," }}{% endfor %}', ['items' => [['name' => 'a'], ['name' => 'b']]], 'A,B'],
            ['{{ total|number_format(2) }} {{ "2026-12-09"|date("Y/m/d") }} {{ "2026-12-09"|date_modify("+1 day")|date("md") }}', ['total' => 1234.5], '1,234.50 2026/12/09 1210'],
            ['{{ "%s-%05.1f"|format("a", 3.14159) }} {{ (-3)|abs }} {{ 2.6|round }} {{ "abc"|reverse }} {{ "abcdef"|slice(1, 2) }}', [], 'a-003.1 3 3 cba bc'],
            ['{{ list|join(",") }} {{ list|first }} {{ list|last }} {{ list|length }} {{ list|keys|join }} {{ list|merge([4])|join }}', ['list' => [1, 2, 3]], '1,2,3 1 3 3 012 1234'],
            ['{{ [1,2,3]|batch(2)|length }} {{ "a,b"|split(",")|join("|") }}', [], '2 a|b'],
            ['{{ " hi "|trim|capitalize }} {{ "HELLO world"|lower|title }} {{ "<b>x</b>"|striptags }} {{ "a\nb"|nl2br }}', [], 'Hi Hello World x a<br />' . "\n" . 'b'],
            ['{{ missing|default("dflt") }} {{ "a"|e }} {{ "a"|escape("js") }} {{ "x"|replace({x: "y"}) }}', [], 'dflt a a y'],
            ['{{ max(1, 5) }} {{ min([3, 2]) }} {{ range(1, 3)|join }} {{ cycle(["a", "b"], 1) }} {{ random([7]) }} {{ date("2026-01-02")|date("Y") }}', [], '5 2 123 b 7 2026'],
            ['{{ "é"|convert_encoding("ISO-8859-1", "UTF-8")|length }}', [], '1'],
            ['x={{ o }} {{ o|upper }} {{ m }}', ['o' => new TwigSandboxSecret(), 'm' => new Markup('<b>m</b>', 'UTF-8')], 'x=STR STR <b>m</b>'],
            ['{{ d|date("Y") }}', ['d' => new DateTime('2026-05-01')], '2026'],
        ];

        foreach ($cases as list($template, $data, $expected)) {
            $this->assertSame($expected, render($template, $data), $template);
        }
    }

    public function testCodeExecutionPayloadsAreBlocked() {
        $payloads = [
            '{{ ["id"]|filter("system") }}',
            '{{ ["id"]|filter("system")|join }}',
            '{{ ["id"]|map("system")|join }}',
            '{{ ["id"]|map("passthru")|join }}',
            '{{ ["id", 0]|reduce("system") }}',
            '{{ ["id", "x"]|sort("system")|join }}',
            '{{ ["a", "b"]|sort|join }}',
            '{{ ["id"]|filter(v => v)|join }}',
            '{{ {"id": "system"}|map((v, k) => k)|join }}',
        ];

        foreach ($payloads as $template) {
            $this->assertInstanceOf(SecurityError::class, $this->blocked($template), $template);
        }
    }

    public function testSecretDisclosurePayloadsAreBlocked() {
        $payloads = [
            '{{ constant("PHP_VERSION") }}',
            '{{ constant("DB_PASSWORD") }}',
            '{{ constant("Twig\\\\Environment::VERSION") }}',
            '{{ _self.env.cache }}',
            '{{ _self.getTemplateName() }}',
            '{{ source("template") }}',
            '{{ include("template") }}',
            '{% include "template" %}',
            '{% embed "template" %}{% endembed %}',
            '{% block b %}x{% endblock %}',
            '{% macro m() %}x{% endmacro %}',
            '{% import _self as m %}',
            '{% from _self import m %}',
            '{% do 1 + 1 %}',
            '{% sandbox %}{% include "template" %}{% endsandbox %}',
            '{% flush %}',
            '{% deprecated "x" %}',
            '{{ attribute(o, "secret") }}',
            '{% extends "template" %}',
            '{% extends _self %}',
            '{% extends ["template"] %}',
            '{% if 1 %}{% extends "template" %}{% endif %}',
            '{% use "template" %}',
            '{% use "a\'.PHP_VERSION.\'" with b as c %}',
        ];

        foreach ($payloads as $template) {
            $this->assertInstanceOf(Error::class, $this->blocked($template, ['o' => new TwigSandboxSecret()]), $template);
        }
    }

    public function testObjectMethodsAndPropertiesAreBlocked() {
        $data = ['o' => new TwigSandboxSecret(), 'd' => new DateTime('2026-05-01')];

        foreach (['{{ o.secret() }}', '{{ o.getSecret }}', '{{ o.secret }}', '{{ d.format("Y") }}', '{{ d.timezone }}', '{% for k in o.secret %}{% endfor %}', '{{ [o]|column("secret")|join }}', '{{ o|json_encode|raw }}', '{{ {a: 1}|json_encode }}', '{{ [{n: 1}]|column("n")|join }}'] as $template) {
            $this->assertInstanceOf(SecurityError::class, $this->blocked($template, $data), $template);
        }

        $this->assertSame('STR', render('{{ o.__toString() }}', $data));
        $this->assertSame('STR', render('{{ o.__TOSTRING() }}', $data));
    }

    public function testRenderUsesFreshSandboxedEnvironment() {
        $this->blocked('{{ constant("PHP_EOL") }}');

        $this->assertSame('ok', render('{{ v }}', ['v' => 'ok']));
        $this->assertInstanceOf(SecurityError::class, $this->blocked('{{ constant("PHP_EOL") }}'));
    }

    public function testSandboxExtensionCanBeDisabledForTrustedTemplates() {
        $twig = new Environment(new ArrayLoader([
            'trusted' => 'TRUSTED {{ constant("PHP_EOL")|length }}{% block b %}B{% endblock %}',
            'logo' => '{{ include(template_from_string(logo), sandboxed = true) }}',
            'code' => '{{ include(template_from_string(code)) }}',
            'page' => '[{{ include(template_from_string(logo), sandboxed = true) }}][{{ include(template_from_string(code)) }}]',
            'blocks' => '{% block secret %}{{ constant("PHP_EOL")|length }}{% endblock %}',
        ]));

        $twig->addExtension(new StringLoaderExtension());
        twig_sandbox($twig, false);

        $this->assertSame('1', $twig->render('code', ['code' => '{% use "blocks" %}{{ block("secret") }}']));
        $this->assertSame('1', $twig->render('code', ['code' => '{{ constant("PHP_EOL")|length }}']));
        $this->assertSame('[LOGO][1]', $twig->render('page', ['logo' => 'LOGO', 'code' => '{{ constant("PHP_EOL")|length }}']));
        $this->assertSame('<b>x</b>', $twig->render('logo', ['logo' => '<b>{{ "x" }}</b>']));

        $this->assertSame('TRUSTED 1C', $twig->render('code', ['code' => '{% extends "trusted" %}{% block b %}C{% endblock %}']));

        foreach (['{{ constant("PHP_EOL") }}', '{{ ["id"]|filter("system") }}', '{{ include(template_from_string("x")) }}', '{{ _self.env }}', '{% extends "trusted" %}', '{% extends "page" %}', '{% extends "logo" %}', '{% use "blocks" %}{{ block("secret") }}', '{% use "blocks" with secret as x %}{{ block("x") }}', '{{ include("trusted") }}', '{{ source("trusted") }}'] as $logo) {
            try {
                $twig->render('logo', ['logo' => $logo]);
                $this->fail("not blocked: {$logo}");
            } catch (SecurityError $e) {
                $this->assertInstanceOf(SecurityError::class, $e);
            } catch (RuntimeError $e) {
                $this->assertTrue(self::isUndefinedSelfMacro($e), $e->getMessage());
            }
        }
    }

    public function testUseTemplateNameCannotInjectCodeOutsideSandbox() {
        $twig = new Environment(new ArrayLoader([
            'blocks' => '{% block hi %}HI{% endblock %}',
            'base' => 'B{% block x %}{% endblock %}',
            'page' => '{% use "blocks" with hi as hello %}[{{ block("hello") }}]',
        ]));

        $twig->addExtension(new StringLoaderExtension());
        twig_sandbox($twig, false);

        $this->assertSame('[HI]', $twig->render('page'));

        foreach (['{% use "a\'.PHP_VERSION.\'" with b as c %}', '{% use "a b" %}', '{% embed "base" %}{% use "a\'.PHP_VERSION.\'" with b as c %}{% endembed %}'] as $template) {
            try {
                $twig->createTemplate($template);
                $this->fail("not rejected: {$template}");
            } catch (SyntaxError $e) {
                $this->assertStringStartsWith('Invalid template name in "use"', $e->getRawMessage());
            }
        }
    }

    public function testViewTwigSandboxesEditableStrings() {
        $results = self::view([
            'plain' => ['logo' => '後台管理系統'],
            'html label' => ['logo' => '<b>{{ label("error.invalid-line-state") }}</b>'],
            'custom filters' => ['logo' => '{{ "/x"|url }} {{ "a?b"|base64_urlencode|base64_urldecode }}'],
            'cfg' => ['logo' => '{{ cfg("system.debug") }}'],
            'query' => ['logo' => '{{ query("Member") }}'],
            'file function' => ['logo' => '{{ file("x") }}'],
            'blocks' => ['logo' => '{{ blocks("x") }}'],
            'constant' => ['logo' => '{{ constant("DB_PASSWORD") }}'],
            'filter system' => ['logo' => '{{ ["id"]|filter("system") }}'],
            'nested template_from_string' => ['logo' => '{{ include(template_from_string("{{ constant(\'PHP_EOL\') }}")) }}'],
            'controller method' => ['logo' => '{{ controller.secret() }}'],
            'controller property' => ['logo' => '{{ controller.secret }}'],
            'controller column' => ['logo' => '{{ [controller]|column("secret")|join }}'],
            'controller json_encode' => ['logo' => '{{ controller|json_encode|raw }}'],
            'extends page' => ['logo' => '{% extends "page.twig" %}'],
            'trusted after sandbox' => ['logo' => 'L', 'code' => '{{ constant("PHP_EOL")|length }}{{ controller.secret() }}'],
        ]);

        $this->assertSame('[後台管理系統][]', $results['plain']);
        $this->assertSame('[<b><span data-edit="error.invalid-line-state">狀態錯誤</span></b>][]', $results['html label']);
        $this->assertSame('[http://shop.example.com/x a?b][]', $results['custom filters']);
        $this->assertSame('[L][1S3CRET]', $results['trusted after sandbox']);

        foreach (['cfg', 'query', 'file function', 'blocks', 'constant', 'filter system', 'nested template_from_string', 'controller method', 'controller property', 'controller column', 'controller json_encode', 'extends page'] as $label) {
            $this->assertSame('SecurityError', $results[$label], $label);
        }
    }

    private static function view($cases) {
        $dir = APP_DATA . 'twig-' . bin2hex(random_bytes(4)) . '/';
        mkdir($dir . 'res/view/twig', 0700, true);
        file_put_contents($dir . 'res/view/twig/page.twig', '[{{ include(template_from_string(result.logo), sandboxed = true) }}][{{ include(template_from_string(result.code ?? "")) }}]');
        $vendor = getenv('MATRIX_VENDOR') ?: APP_HOME . 'vendor';

        file_put_contents($dir . 'view.php', sprintf('<?php
$_SERVER["HTTP_HOST"] = "shop.example.com";
define("APP_HOME", %s); define("APP_DATA", %s); define("APP_LOG", APP_DATA . "log/"); define("APP_ROOT", "/"); define("APP_PATH", "/");
define("RESOURCE_FOLDERS", ["test" => %s, "core" => APP_HOME]); define("LANGUAGE", "tw"); define("LANGUAGES", ["tw"]); define("MULTILINGUAL", false);
define("DB_PASSWORD", "TOP-SECRET");
require %s; require APP_HOME . "include/functions.php";
spl_autoload_register(function ($name) { $file = find_resource("class/" . str_replace("\\\\", "/", $name) . ".php"); if ($file !== false) { isolate_require($file); } }, true, true);
$controller = new class() { public $secret = "S3CRET"; public function secret() { return "S3CRET"; } };
$out = [];
foreach (%s as $label => $result) {
    ob_start();
    try {
        (new matrix\view\Twig("page.twig"))->render($controller, [], $result);
        $out[$label] = ob_get_clean();
    } catch (Throwable $e) {
        ob_end_clean();
        $out[$label] = $e instanceof Twig\Sandbox\SecurityError ? "SecurityError" : get_class($e) . ": " . $e->getMessage();
    }
}
echo json_encode($out);
', var_export(APP_HOME, true), var_export($dir . 'data/', true), var_export($dir . 'res/', true), var_export("{$vendor}/autoload.php", true), var_export($cases, true)));

        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($dir . 'view.php') . ' 2>&1', $output, $status);
        exec('rm -rf ' . escapeshellarg($dir));

        $result = json_decode(implode("\n", $output), true);

        if ($status !== 0 || !is_array($result)) {
            self::fail("subprocess failed ({$status}): " . implode("\n", $output));
        }

        return $result;
    }

}
