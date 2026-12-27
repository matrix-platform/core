<?php

namespace Tests\Integration;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\DbGuard;

abstract class DatabaseTestCase extends TestCase {

    private static $pdo;

    protected static function pdo() {
        if (self::$pdo === null) {
            DbGuard::assert(DB_NAME);

            self::$pdo = new PDO(DB_NAME, DB_USER, DB_PASSWORD, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        }

        return self::$pdo;
    }

    protected function setUp(): void {
        if (!defined('DB_NAME')) {
            $this->markTestSkipped('TEST_DB_DSN is not set');
        }

        defined('CONTROLLER') || define('CONTROLLER', '/test');
        defined('REMOTE_ADDR') || define('REMOTE_ADDR', '127.0.0.1');

        $pdo = self::pdo();
        $tables = $pdo->query("SELECT tablename FROM pg_tables WHERE schemaname = 'public'")->fetchAll(PDO::FETCH_COLUMN);

        if ($tables) {
            $pdo->exec('TRUNCATE ' . implode(', ', $tables) . ' CASCADE');
        }

        $pdo->exec(file_get_contents(APP_HOME . 'doc/pgsql/data.sql'));
    }

}
