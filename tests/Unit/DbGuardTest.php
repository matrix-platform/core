<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Support\DbGuard;

class DbGuardTest extends TestCase {

    public function allowed() {
        return [
            ['pgsql:host=/tmp/tmp.abc;dbname=matrix_test'],
            ['pgsql:host=127.0.0.1;port=55432;dbname=matrix_test'],
            ['pgsql:host=localhost;dbname=matrix_test_s3'],
        ];
    }

    public function rejected() {
        return [
            'remote host' => ['pgsql:host=10.0.0.90;dbname=matrix_test'],
            'missing host' => ['pgsql:dbname=matrix_test'],
            'not a test database' => ['pgsql:host=localhost;dbname=ckl_db'],
            'hostaddr override' => ['pgsql:host=localhost;hostaddr=10.0.0.90;dbname=matrix_test'],
            'smuggled by space' => ['pgsql:host=localhost;dbname=x hostaddr=10.0.0.90 dbname=matrix_test'],
            'service file' => ['pgsql:service=prod;dbname=matrix_test'],
            'duplicate key' => ['pgsql:host=localhost;dbname=matrix_test;dbname=ckl_db'],
            'host list' => ['pgsql:host=/tmp,10.0.0.90;dbname=matrix_test'],
            'other driver' => ['mysql:host=localhost;dbname=matrix_test'],
        ];
    }

    /**
     * @dataProvider allowed
     * @doesNotPerformAssertions
     */
    public function testLocalTestDatabaseIsAllowed($dsn) {
        DbGuard::assert($dsn);
    }

    /**
     * @dataProvider rejected
     */
    public function testEverythingElseIsRejected($dsn) {
        $this->expectException(RuntimeException::class);

        DbGuard::assert($dsn);
    }

}
