<?php //>

// 用法：php judge.php <結果目錄>
// 每個工作有 <名稱>.xml（JUnit）、<名稱>.log、<名稱>.exit。不只看結束碼：沒有報告、報告不完整、
// 結束碼非 0 卻沒有失敗的測試、整次沒有執行到任何測試，都算失敗。

$folder = rtrim($argv[1], '/');
$problems = [];
$failures = [];
$skips = [];
$executed = 0;
$table = '';

foreach (glob("{$folder}/*.exit") as $file) {
    $name = basename($file, '.exit');
    $code = trim(file_get_contents($file));
    $xml = @simplexml_load_file("{$folder}/{$name}.xml");
    $tail = implode("\n", array_slice(explode("\n", trim((string) @file_get_contents("{$folder}/{$name}.log"))), -30));

    if ($xml === false) {
        $problems[] = "{$name}：沒有產生完整的 JUnit 報告（結束碼 {$code}）\n{$tail}";
        continue;
    }

    $count = ['pass' => 0, 'fail' => 0, 'skip' => 0];
    $time = 0;

    foreach ($xml->xpath('//testcase') as $case) {
        $title = trim("{$case['class']}::{$case['name']}", ':');
        $time += (float) $case['time'];

        if (isset($case->failure) || isset($case->error)) {
            $count['fail']++;
            $failures[] = "{$title}\n" . implode("\n", array_slice(explode("\n", trim($case->failure . $case->error)), 0, 40));
        } else if (isset($case->skipped)) {
            $count['skip']++;
            $skips[] = $title;
        } else if (!preg_match('/\.test\.mjs$/', $case['name'])) {
            // node 在檔案內沒有符合篩選的測試時，把檔案本身列為通過
            $count['pass']++;
        }
    }

    $executed += $count['pass'] + $count['fail'];

    if ($code !== '0' && !$count['fail']) {
        $problems[] = "{$name}：結束碼 {$code}，但沒有失敗的測試\n{$tail}";
    }

    $line = sprintf('%-14s 通過 %d，失敗 %d，略過 %d（%.0f 秒）', $name, $count['pass'], $count['fail'], $count['skip'], $time);
    $table .= "- {$line}\n";

    echo $line, "\n";
}

if (!$executed) {
    $problems[] = '沒有執行到任何測試';
}

$passed = !$problems && !$failures;
$summary = '# ' . ($passed ? '通過' : '失敗') . "\n\n{$table}";

foreach (['問題' => $problems, '失敗的測試' => $failures, '略過的測試' => $skips] as $title => $items) {
    if ($items) {
        $summary .= "\n## {$title}\n\n" . implode("\n\n", $items) . "\n";
    }
}

file_put_contents("{$folder}/summary.md", $summary);

foreach (array_slice(array_merge($problems, $failures), 0, 20) as $item) {
    echo "\n", implode("\n", array_map(function ($line) {
        return mb_strimwidth($line, 0, 300, '…');
    }, array_slice(explode("\n", $item), 0, 12))), "\n";
}

exit($passed ? 0 : 1);
