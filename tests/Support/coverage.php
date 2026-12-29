<?php //>

// 有 TEST_COVERAGE 時，把這個行程執行到的行寫成一個檔。每個 HTTP 請求都是獨立行程，由 coverage-report.php 合併。

if (getenv('TEST_COVERAGE') && function_exists('pcov\start')) {
    register_shutdown_function(function () {
        pcov\stop();

        $root = dirname(__DIR__, 2) . '/';
        $lines = [];

        foreach (pcov\collect(pcov\all) as $file => $hits) {
            if (preg_match('#^' . preg_quote($root, '#') . '(class|controller|include|table)/#', $file)) {
                $lines[substr($file, strlen($root))] = array_keys(array_filter($hits, function ($count) {
                    return $count > 0;
                }));
            }
        }

        file_put_contents(getenv('TEST_COVERAGE') . '/' . bin2hex(random_bytes(12)) . '.json', json_encode($lines));
    });

    pcov\start();
}
