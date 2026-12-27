<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

class ConventionCheckTest extends TestCase {

    private const ENVIRONMENT_SKIPS = [
        'TEST_DB_DSN is not set',
        'php-cgi is not installed',
        'php-cgi is not available',
        'GD has no WebP support',
    ];

    private static function violations($root) {
        $known = is_file("{$root}/known-issues.md") ? file_get_contents("{$root}/known-issues.md") : '';
        $open = explode('## 已修正', $known)[0];
        $found = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));

        foreach ($files as $file) {
            $path = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));

            if ($file->getExtension() !== 'php' || preg_match('#^(tools|deps)/|(^|/)ConventionCheckTest\.php$#', $path)) {
                continue;
            }

            $source = file_get_contents($file->getPathname());
            $isTest = preg_match('/^\s*(final\s+)?class\s/m', $source) && preg_match('/public function test\w*\(/', $source);

            if ($isTest && !preg_match('#^(Unit|Integration)/.*Test\.php$#', $path)) {
                $found[] = "{$path}: test class outside a suite or not named *Test.php";
            }

            if (strpos($path, 'Unit/') !== 0 && preg_match('/createMock|createStub|getMockBuilder|prophesize|Mockery/', $source)) {
                $found[] = "{$path}: mocks are only allowed in unit tests";
            }

            preg_match_all('/markTestSkipped\(\s*([\'"])(.*?)\1\s*\)/s', $source, $skips);

            foreach ($skips[2] as $reason) {
                if (in_array($reason, self::ENVIRONMENT_SKIPS, true)) {
                    continue;
                }

                if (!preg_match('/^(?:BUG|FLAKY): ([A-Z]+-\d+) /', $reason, $matches) || strpos($open, "| {$matches[1]} |") === false) {
                    $found[] = "{$path}: skip `{$reason}` has no open entry in known-issues.md";
                }
            }
        }

        sort($found);

        return $found;
    }

    public function testTestsFollowConventions() {
        $this->assertSame([], self::violations(dirname(__DIR__)));
    }

    public function testEveryViolationIsReported() {
        $root = APP_DATA . 'convention-' . bin2hex(random_bytes(4));
        mkdir("{$root}/Unit", 0700, true);
        mkdir("{$root}/Integration", 0700, true);

        $class = "<?php\nclass A {\n    public function testA() {\n        %s\n    }\n}\n";

        file_put_contents("{$root}/known-issues.md", "| X-1 | open |\n## 已修正\n| X-2 | fixed |\n");
        file_put_contents("{$root}/Unit/WrongName.php", sprintf($class, ''));
        file_put_contents("{$root}/Integration/MockTest.php", sprintf($class, '$this->createMock(Foo::class);'));
        file_put_contents("{$root}/Unit/SkipTest.php", sprintf($class, "\$this->markTestSkipped('BUG: X-1 ok'); \$this->markTestSkipped('BUG: X-2 fixed'); \$this->markTestSkipped('later');"));

        $this->assertSame([
            'Integration/MockTest.php: mocks are only allowed in unit tests',
            'Unit/SkipTest.php: skip `BUG: X-2 fixed` has no open entry in known-issues.md',
            'Unit/SkipTest.php: skip `later` has no open entry in known-issues.md',
            'Unit/WrongName.php: test class outside a suite or not named *Test.php',
        ], self::violations($root));
    }

}
