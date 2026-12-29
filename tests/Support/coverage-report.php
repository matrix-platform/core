<?php //>

// 用法：php coverage-report.php <TEST_COVERAGE 目錄> <輸出檔>
// 沒有被載入的檔以 0% 計入。與 tests/README.md 的「覆蓋率基準（行）：N%」比對，低於基準時結束碼為 1。

$root = dirname(__DIR__, 2) . '/';

require getenv('PHPUNIT_VENDOR') . '/autoload.php';

use SebastianBergmann\CodeCoverage\StaticAnalysis\ParsingFileAnalyser;

$hits = [];

foreach (glob("{$argv[1]}/*.json") as $file) {
    foreach (json_decode(file_get_contents($file), true) as $path => $lines) {
        $hits[$path] = ($hits[$path] ?? []) + array_flip($lines);
    }
}

$analyser = new ParsingFileAnalyser(true, true);
$rows = [];
$covered = $total = 0;

foreach (['class', 'controller', 'include', 'table'] as $folder) {
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . $folder, FilesystemIterator::SKIP_DOTS)) as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }

        $path = substr($file->getPathname(), strlen($root));
        $executable = $analyser->executableLinesIn($file->getPathname());
        $missed = array_keys(array_diff_key($executable, $hits[$path] ?? []));

        $covered += count($executable) - count($missed);
        $total += count($executable);
        $rows[$path] = [count($executable) - count($missed), count($executable), $missed];
    }
}

ksort($rows);

$percent = floor($covered / $total * 1000) / 10;
$report = "覆蓋率（行）：{$percent}%（{$covered} / {$total}）\n\n| 檔案 | 涵蓋 | 未涵蓋的行 |\n|---|---|---|\n";

foreach ($rows as $path => list($count, $all, $missed)) {
    if ($missed) {
        $report .= "| {$path} | {$count} / {$all} | " . implode(' ', $missed) . " |\n";
    }
}

file_put_contents($argv[2], $report);

echo strtok($report, "\n"), "\n";

if (!preg_match('/^覆蓋率基準（行）：([\d.]+)%/m', (string) @file_get_contents("{$root}tests/README.md"), $matches)) {
    echo "tests/README.md 沒有「覆蓋率基準（行）：N%」\n";
    exit(1);
}

if ($percent < (float) $matches[1]) {
    echo "低於基準 {$matches[1]}%\n";
    exit(1);
}
