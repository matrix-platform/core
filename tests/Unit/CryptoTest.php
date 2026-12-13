<?php

namespace Tests\Unit;

use matrix\utility\Func;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class CryptoTest extends TestCase {

    private static function legacyEncrypt($payload, $key = null, $iv = null, $safe = false) {
        $key = $key ?? 'SECRET';
        $data = openssl_encrypt($payload, 'AES-256-GCM', $key, OPENSSL_RAW_DATA, $iv ?: $key, $tag);

        return $safe ? base64_urlencode($data . $tag) : base64_encode($data . $tag);
    }

    public function testDefaultKeyFileIsGenerated() {
        encrypt_data('x');

        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', file_get_contents(APP_DATA . 'aes-key'));
        $this->assertCount(1, glob(APP_DATA . 'aes*'));
    }

    public function testRoundTripWithRandomOutput() {
        $a = encrypt_data('{"id":123}');
        $b = encrypt_data('{"id":123}');

        $this->assertNotSame($a, $b);
        $this->assertSame('{"id":123}', decrypt_data($a));
        $this->assertSame('{"id":123}', decrypt_data($b));
    }

    public function testOutputIsAlwaysUrlSafe() {
        $all = '';

        for ($i = 0; $i < 300; $i++) {
            $all .= encrypt_data(random_bytes(20), null, null, false);
        }

        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]+$/', $all);
    }

    public function testOutputIsSixteenCharsLongerThanLegacy() {
        $this->assertSame(16, strlen(encrypt_data('{"id":123}')) - strlen(rtrim(self::legacyEncrypt('{"id":123}', null, null, true), '=')));
    }

    public function testNewTokenIsNotDecryptableWithLegacySecret() {
        $data = base64_urldecode(encrypt_data('{"id":123}'));

        $this->assertFalse(@openssl_decrypt(substr($data, 0, -16), 'AES-256-GCM', 'SECRET', OPENSSL_RAW_DATA, 'SECRET', substr($data, -16)));
    }

    public function testPayloadTypes() {
        $this->assertSame('', decrypt_data(encrypt_data('')));
        $this->assertSame('456', decrypt_data(Func::encrypt(456)));
        $this->assertSame('中文', Func::decrypt(Func::encrypt('中文', 'k1'), 'k1'));
    }

    public function testKeysAreSeparated() {
        $this->assertFalse(decrypt_data(encrypt_data('x', 'k1'), 'k2'));
        $this->assertFalse(decrypt_data(encrypt_data('x'), 'k1'));
        $this->assertFalse(decrypt_data(encrypt_data('x', 'k1')));
        $this->assertSame('x', decrypt_data(encrypt_data('x', '')));
    }

    public function testTamperedTokenIsRejected() {
        $data = base64_urldecode(encrypt_data('{"id":123}'));

        foreach ([0, 12, 20, strlen($data) - 1] as $position) {
            $tampered = $data;
            $tampered[$position] = chr(ord($tampered[$position]) ^ 1);
            $this->assertFalse(decrypt_data(base64_urlencode($tampered)), "position {$position}");
        }
    }

    public function testInvalidInputIsRejected() {
        foreach ([null, ['x'], '', 'abc', 123, '!!!'] as $input) {
            $this->assertFalse(decrypt_data($input), var_export($input, true));
        }
    }

    public function testLegacyTokensAreAcceptedByDefault() {
        $this->assertSame('{"share_id":9}', decrypt_data(self::legacyEncrypt('{"share_id":9}', null, null, true)));
        $this->assertSame('{"share_id":9}', decrypt_data(self::legacyEncrypt('{"share_id":9}')));
        $this->assertSame('{"id":1}', Func::decrypt(self::legacyEncrypt('{"id":1}', 'smtp-pass'), 'smtp-pass'));
        $this->assertSame('p', decrypt_data(self::legacyEncrypt('p', 'kk', 'ivivivivivii'), 'kk', 'ivivivivivii'));
        $this->assertFalse(decrypt_data(self::legacyEncrypt('p', 'kk'), 'zz'));
    }

    public function testMailQueueRoundTrip() {
        $log = json_encode(['id' => 5, 'receiver' => 'a@b.c']);
        $payload = json_decode(json_encode(['mailer' => 'm', 'data' => Func::encrypt($log, 'smtp-pass')]), true);

        $this->assertSame(5, json_decode(Func::decrypt($payload['data'], 'smtp-pass'), true)['id']);
    }

    public function testAesPrimitives() {
        $key = random_bytes(32);
        $data = aes_encrypt('hello', $key);

        $this->assertSame(12 + 5 + 16, strlen($data));
        $this->assertSame('hello', aes_decrypt($data, $key));
        $this->assertFalse(aes_decrypt($data, random_bytes(32)));
        $this->assertFalse(aes_decrypt($data, 'short'));
        $this->assertFalse(aes_decrypt(substr($data, 0, 27), $key));
        $this->assertFalse(aes_decrypt(null, $key));
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testKeyFileIsReusedAcrossProcesses() {
        file_put_contents(APP_DATA . 'aes-key', str_repeat('ab', 32));
        $token = encrypt_data('x');

        $this->assertSame(str_repeat('ab', 32), file_get_contents(APP_DATA . 'aes-key'));
        $this->assertSame('x', aes_decrypt(base64_urldecode($token), hex2bin(str_repeat('ab', 32))));
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testCorruptKeyFileThrows() {
        file_put_contents(APP_DATA . 'aes-key', 'broken');
        $this->expectException(RuntimeException::class);
        encrypt_data('x');
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testLegacyDecryptCanBeDisabled() {
        set_cfg('system.legacy-decrypt', false);

        $this->assertFalse(decrypt_data(self::legacyEncrypt('x', null, null, true)));
        $this->assertFalse(Func::decrypt(self::legacyEncrypt('x', 'smtp-pass'), 'smtp-pass'));
        $this->assertSame('x', decrypt_data(encrypt_data('x')));
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testCustomDefaultKey() {
        set_cfg('system.default-key', 'custom-secret');
        $token = encrypt_data('x');

        $this->assertFileDoesNotExist(APP_DATA . 'aes-key');
        $this->assertSame('x', aes_decrypt(base64_urldecode($token), hash('sha256', 'custom-secret', true)));
        $this->assertSame('x', decrypt_data(self::legacyEncrypt('x', 'custom-secret', null, true)));
        $this->assertFalse(decrypt_data(self::legacyEncrypt('x', null, null, true)));
    }

    public function testConcurrentKeyGenerationYieldsSingleKey() {
        $dir = sys_get_temp_dir() . '/matrix-test-race-' . bin2hex(random_bytes(4)) . '/';
        mkdir($dir, 0700);
        $script = $dir . 'race.php';
        $vendor = getenv('MATRIX_VENDOR') ?: APP_HOME . 'vendor';

        file_put_contents($script, sprintf('<?php
define("APP_HOME", %s); define("APP_DATA", %s); define("RESOURCE_FOLDERS", ["core" => APP_HOME]); define("LANGUAGE", "tw"); define("LANGUAGES", ["tw"]);
require %s; require APP_HOME . "include/functions.php";
usleep(random_int(0, 2000));
echo encrypt_data("race");
', var_export(APP_HOME, true), var_export($dir . 'data/', true), var_export("{$vendor}/autoload.php", true)));

        $processes = [];

        for ($i = 0; $i < 20; $i++) {
            $processes[] = popen(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script), 'r');
        }

        $tokens = array_map(function ($process) {
            $output = stream_get_contents($process);
            pclose($process);
            return $output;
        }, $processes);

        $key = hex2bin(trim(file_get_contents($dir . 'data/aes-key')));
        $files = glob($dir . 'data/*');
        exec('rm -rf ' . escapeshellarg($dir));

        $this->assertCount(1, $files);

        foreach ($tokens as $token) {
            $this->assertSame('race', aes_decrypt(base64_urldecode($token), $key));
        }
    }

}
