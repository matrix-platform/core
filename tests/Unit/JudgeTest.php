<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

class JudgeTest extends TestCase {

    private static function judge($code, $xml) {
        $folder = sys_get_temp_dir() . '/judge-' . bin2hex(random_bytes(4));

        mkdir($folder);
        file_put_contents("{$folder}/job.exit", $code);
        file_put_contents("{$folder}/job.log", '');

        if ($xml !== null) {
            file_put_contents("{$folder}/job.xml", $xml);
        }

        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__) . '/Support/judge.php') . ' ' . escapeshellarg($folder), $output, $status);

        return [$status, implode("\n", $output)];
    }

    public function testPassesOnlyWhenTestsRanAndSucceeded() {
        $this->assertSame(0, self::judge(0, '<testsuites><testcase name="a"/></testsuites>')[0]);
    }

    /** @dataProvider failures */
    public function testFailures($code, $xml, $message) {
        [$status, $output] = self::judge($code, $xml);

        $this->assertSame(1, $status);
        $this->assertStringContainsString($message, $output);
    }

    public static function failures() {
        return [
            '沒有報告' => [0, null, '沒有產生完整的 JUnit 報告'],
            '報告不完整' => [0, '<testsuites><testcase name="a"/>', '沒有產生完整的 JUnit 報告'],
            '測試失敗但結束碼是 0' => [0, '<testsuites><testcase name="a"><failure>壞了</failure></testcase></testsuites>', '壞了'],
            '結束碼非 0 但沒有失敗' => [255, '<testsuites><testcase name="a"/></testsuites>', '結束碼 255'],
            '沒有測試' => [0, '<testsuites/>', '沒有執行到任何測試'],
            '全部略過' => [0, '<testsuites><testcase name="a"><skipped/></testcase></testsuites>', '沒有執行到任何測試'],
            'node 把檔案列為通過' => [0, '<testsuites><testcase name="tests/Unit/a.test.mjs"/></testsuites>', '沒有執行到任何測試'],
        ];
    }

}
