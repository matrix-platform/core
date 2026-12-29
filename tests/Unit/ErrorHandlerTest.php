<?php

namespace Tests\Unit;

use PHPUnit\Framework\Error\Deprecated;
use PHPUnit\Framework\TestCase;

/**
 * Support/errors.php：core 的棄用訊息讓測試失敗，相依套件的不計。
 */
class ErrorHandlerTest extends TestCase {

    private static function raise($file) {
        $handler = set_error_handler(null);
        restore_error_handler();

        return $handler(E_DEPRECATED, 'old', $file, 1);
    }

    public function testDeprecationInCoreFailsTheTest() {
        try {
            self::raise(APP_HOME . 'include/functions.php');
        } catch (Deprecated $error) {
            $this->assertSame('old', $error->getMessage());

            return;
        }

        $this->fail('棄用訊息沒有轉成例外');
    }

    public function testDeprecationInDependenciesIsIgnored() {
        $this->assertTrue(self::raise(getenv('MATRIX_VENDOR') . '/intervention/image/src/Image.php'));
    }

}
