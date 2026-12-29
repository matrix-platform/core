<?php

namespace Tests\Unit;

use DOMDocument;
use PHPUnit\Framework\TestCase;

/**
 * 測試的寫法檢查。違反時列出位置與原因。
 */
class ConventionCheckTest extends TestCase {

    /** 「未修正」的登記；測不了的項目在測試欄寫「無（原因）」。 */
    private static function openIssues($root) {
        $known = is_file("{$root}/known-issues.md") ? file_get_contents("{$root}/known-issues.md") : '';

        preg_match_all('/^\| ([A-Z]+-\d+) \|(.*)$/m', explode('## 已修正', $known)[0], $matches);

        return array_combine($matches[1], $matches[2]);
    }

    private static function violations($root) {
        $open = self::openIssues($root);
        $found = [];
        $used = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));

        foreach ($files as $file) {
            $path = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));

            if ($file->getExtension() !== 'php' || preg_match('#^(tools|deps)/|(^|/)ConventionCheckTest\.php$#', $path)) {
                continue;
            }

            $source = file_get_contents($file->getPathname());

            $report = function ($offset, $message) use (&$found, $path, $source) {
                $found[] = $path . ':' . (substr_count($source, "\n", 0, $offset) + 1) . "：{$message}";
            };

            if (preg_match('/^\s*(?:final\s+)?class\s/m', $source, $class, PREG_OFFSET_CAPTURE)
                && preg_match('/public function test\w*\(/', $source)
                && !preg_match('#^(Unit|Feature)/[^/]+Test\.php$#', $path)) {
                $report($class[0][1] + strspn($class[0][0], "\n"), '測試不在 Unit/、Feature/ 或檔名不是 *Test.php，不會被執行');
            }

            if (strpos($path, 'Unit/') === 0) {
                if (preg_match('/\b(DatabaseTestCase|BackendTestCase|DB_NAME)\b/', $source, $match, PREG_OFFSET_CAPTURE)) {
                    $report($match[0][1], 'Unit 不連資料庫');
                }
            } elseif (preg_match('/createMock|createStub|getMockBuilder|prophesize|Mockery/', $source, $match, PREG_OFFSET_CAPTURE)) {
                $report($match[0][1], '只有 Unit 可以用 mock');
            }

            preg_match_all('/markTestSkipped\((?:\s*([\'"])(.*?)\1\s*\))?/s', $source, $skips, PREG_OFFSET_CAPTURE | PREG_SET_ORDER);

            foreach ($skips as $skip) {
                $reason = $skip[2][0] ?? null;

                if ($reason === null) {
                    $report($skip[0][1], 'Skip 的原因必須是字串');
                } elseif (preg_match('/^(?:BUG|FLAKY): ([A-Z]+-\d+) /', $reason, $matches) && isset($open[$matches[1]])) {
                    $used[$matches[1]] = true;
                } else {
                    $report($skip[0][1], "Skip「{$reason}」在 known-issues.md 沒有未修正的登記");
                }
            }
        }

        foreach ($open as $id => $row) {
            if (!isset($used[$id]) && strpos($row, '無（') === false) {
                $found[] = "known-issues.md：{$id} 沒有對應的測試";
            }
        }

        sort($found);

        return $found;
    }

    public function testTestsFollowConventions() {
        $this->assertSame([], self::violations(dirname(__DIR__)));
    }

    /**
     * testsuite 與目錄對應，沒有斷言的測試與警告不會默默通過。
     */
    public function testPhpunitConfiguration() {
        $document = new DOMDocument();
        $document->load(APP_HOME . 'phpunit.xml');

        $suites = [];

        foreach ($document->getElementsByTagName('testsuite') as $suite) {
            $suites[$suite->getAttribute('name')] = trim($suite->textContent);
        }

        $this->assertSame(['Unit' => 'tests/Unit', 'Integration' => 'tests/Feature'], $suites);
        $this->assertSame('true', $document->documentElement->getAttribute('failOnRisky'));
        $this->assertSame('true', $document->documentElement->getAttribute('failOnWarning'));
    }

    public function testEveryViolationIsReported() {
        $root = APP_DATA . 'convention-' . bin2hex(random_bytes(4));

        foreach (['Unit', 'Feature', 'Other'] as $folder) {
            mkdir("{$root}/{$folder}", 0700, true);
        }

        $class = "<?php\nclass A {\n    public function testA() {\n        %s\n    }\n}\n";

        file_put_contents("{$root}/known-issues.md", "| X-1 | 問題 | 測試 |\n| X-3 | 問題 | 測試 |\n| X-4 | 問題 | 無（看不到影響） |\n## 已修正\n| X-2 | 問題 | 測試 |\n");
        file_put_contents("{$root}/Unit/WrongName.php", sprintf($class, ''));
        file_put_contents("{$root}/Other/PlaceTest.php", sprintf($class, ''));
        file_put_contents("{$root}/Unit/DatabaseTest.php", sprintf($class, 'new PDO(DB_NAME);'));
        file_put_contents("{$root}/Feature/MockTest.php", sprintf($class, '$this->createMock(Foo::class);'));
        file_put_contents("{$root}/Unit/SkipTest.php", sprintf($class, "\$this->markTestSkipped('BUG: X-1 ok');\n\$this->markTestSkipped('BUG: X-2 fixed');\n\$this->markTestSkipped('later');\n\$this->markTestSkipped(\$reason);"));

        $this->assertSame([
            'Feature/MockTest.php:4：只有 Unit 可以用 mock',
            'Other/PlaceTest.php:2：測試不在 Unit/、Feature/ 或檔名不是 *Test.php，不會被執行',
            'Unit/DatabaseTest.php:4：Unit 不連資料庫',
            'Unit/SkipTest.php:5：Skip「BUG: X-2 fixed」在 known-issues.md 沒有未修正的登記',
            'Unit/SkipTest.php:6：Skip「later」在 known-issues.md 沒有未修正的登記',
            'Unit/SkipTest.php:7：Skip 的原因必須是字串',
            'Unit/WrongName.php:2：測試不在 Unit/、Feature/ 或檔名不是 *Test.php，不會被執行',
            'known-issues.md：X-3 沒有對應的測試',
        ], self::violations($root));
    }

}
