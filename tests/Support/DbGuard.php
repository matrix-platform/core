<?php

namespace Tests\Support;

use RuntimeException;

/**
 * 整合測試每次執行前會 TRUNCATE 全部資料表，所以只允許本機、庫名以 _test 結尾的 PostgreSQL。
 */
class DbGuard {

    public static function assert($dsn) {
        if (strncmp((string) $dsn, 'pgsql:', 6) !== 0) {
            throw new RuntimeException('DbGuard: only pgsql test databases are allowed');
        }

        $params = [];

        foreach (preg_split('/;/', substr($dsn, 6), 0, PREG_SPLIT_NO_EMPTY) as $pair) {
            list($key, $value) = array_pad(explode('=', $pair, 2), 2, '');

            // PDO 把分號換成空白交給 libpq，值裡的空白、引號、反斜線可以夾帶或蓋掉其他參數
            if (!in_array($key, ['host', 'port', 'dbname'], true) || isset($params[$key]) || preg_match('/[\s\'\\\\]/', $value)) {
                throw new RuntimeException("DbGuard: DSN parameter `{$key}` is not allowed");
            }

            $params[$key] = $value;
        }

        $host = $params['host'] ?? '';

        if (!in_array($host, ['127.0.0.1', 'localhost'], true) && !preg_match('/^\/[^,]*$/', $host)) {
            throw new RuntimeException("DbGuard: host `{$host}` is not local");
        }

        if (!preg_match('/_test(_s\d+)?$/D', $params['dbname'] ?? '')) {
            throw new RuntimeException('DbGuard: database name must end with _test');
        }
    }

}
