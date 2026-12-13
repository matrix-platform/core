<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

class ProxyTest extends TestCase {

    private static function web($server, $constants = []) {
        $dir = APP_DATA . 'proxy-' . bin2hex(random_bytes(4)) . '/';
        mkdir($dir, 0700);
        $vendor = getenv('MATRIX_VENDOR') ?: APP_HOME . 'vendor';
        $defines = '';

        foreach ($constants as $name => $value) {
            $defines .= sprintf("define(%s, %s);\n", var_export($name, true), var_export($value, true));
        }

        file_put_contents($dir . 'web.php', sprintf('<?php
$_SERVER = %s;
define("APP_HOME", %s); define("APP_DATA", %s); define("APP_LOG", APP_DATA . "log/"); define("APP_ROOT", "/"); define("APP_PATH", "/");
define("RESOURCE_FOLDERS", ["core" => APP_HOME]); define("LANGUAGE", "tw"); define("LANGUAGES", ["tw"]); define("MULTILINGUAL", false);
%s
require %s; require APP_HOME . "include/functions.php";
require APP_HOME . "include/web.php";
echo json_encode(["remote" => REMOTE_ADDR, "https" => defined("HTTPS"), "url" => get_url("/member/line-login")]);
', var_export($server + ['REQUEST_METHOD' => 'GET', 'HTTP_HOST' => 'shop.example.com'], true), var_export(APP_HOME, true), var_export($dir . 'data/', true), $defines, var_export("{$vendor}/autoload.php", true)));

        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($dir . 'web.php') . ' 2>&1', $output, $status);
        exec('rm -rf ' . escapeshellarg($dir));

        $result = json_decode(implode("\n", $output), true);

        if ($status !== 0 || !is_array($result)) {
            self::fail("subprocess failed ({$status}): " . implode("\n", $output));
        }

        return $result;
    }

    private static function trusted($server) {
        return self::web($server, ['TRUSTED_PROXIES' => ['10.0.0.0/8', '2001:db8::/32']]);
    }

    public function testIpMatchesIpv4() {
        $this->assertTrue(ip_matches('10.1.2.3', ['10.0.0.0/8']));
        $this->assertTrue(ip_matches('10.1.2.3', '10.1.2.3'));
        $this->assertTrue(ip_matches('10.1.2.3', '10.1.2.3/32'));
        $this->assertTrue(ip_matches('8.8.8.8', '0.0.0.0/0'));
        $this->assertTrue(ip_matches('172.31.255.255', ['192.168.0.0/16', '172.16.0.0/12']));
        $this->assertTrue(ip_matches('192.168.1.130', '192.168.1.128/25'));

        $this->assertFalse(ip_matches('11.0.0.1', '10.0.0.0/8'));
        $this->assertFalse(ip_matches('172.32.0.0', '172.16.0.0/12'));
        $this->assertFalse(ip_matches('172.15.255.255', '172.16.0.0/12'));
        $this->assertFalse(ip_matches('192.168.1.127', '192.168.1.128/25'));
        $this->assertFalse(ip_matches('10.1.2.4', '10.1.2.3'));
        $this->assertFalse(ip_matches('10.1.2.3', []));
    }

    public function testIpMatchesIpv6() {
        $this->assertTrue(ip_matches('2001:db8::1', '2001:db8::/32'));
        $this->assertTrue(ip_matches('2001:db8:ffff:ffff::1', '2001:db8::/32'));
        $this->assertTrue(ip_matches('2001:dbf::1', '2001:db8::/29'));
        $this->assertTrue(ip_matches('::1', '::1'));
        $this->assertTrue(ip_matches('2001:DB8::1', '2001:db8::1/128'));
        $this->assertTrue(ip_matches('::1', '::/0'));

        $this->assertFalse(ip_matches('2001:db9::1', '2001:db8::/32'));
        $this->assertFalse(ip_matches('2001:dc0::1', '2001:db8::/29'));
        $this->assertFalse(ip_matches('::2', '::1'));
    }

    public function testIpMatchesDoesNotMixFamilies() {
        $this->assertFalse(ip_matches('10.0.0.1', '::/0'));
        $this->assertFalse(ip_matches('::ffff:10.0.0.1', '10.0.0.0/8'));
        $this->assertFalse(ip_matches('2001:db8::1', '0.0.0.0/0'));
    }

    public function testIpMatchesRejectsInvalidInput() {
        foreach ([null, '', 'abc', '10.0.0', '10.0.0.256', ' 10.0.0.1', '10.0.0.1 ', '10.0.0.1/8', 'fe80::1%eth0', ['10.0.0.1'], 167772161] as $ip) {
            $this->assertFalse(ip_matches($ip, ['10.0.0.0/8', '0.0.0.0/0', '::/0']), var_export($ip, true));
        }
    }

    public function testIpMatchesSkipsInvalidRanges() {
        foreach (['10.0.0.0/33', '10.0.0.0/-1', '10.0.0.0/', '10.0.0.0/8/8', '10.0.0.0/a', '10.0.0.0/ 8', '2001:db8::/129', 'abc/8', '', null, '10.0.0.0/8.0'] as $range) {
            $this->assertFalse(ip_matches('10.0.0.1', $range), var_export($range, true));
            $this->assertFalse(ip_matches('2001:db8::1', $range), var_export($range, true));
        }

        $this->assertTrue(ip_matches('10.0.0.1', ['bogus', '10.0.0.0/33', '10.0.0.0/8']));
    }

    public function testWithoutTrustedProxiesKeepsLegacyBehaviour() {
        $result = self::web(['REMOTE_ADDR' => '10.1.1.1', 'HTTP_X_FORWARDED_FOR' => '9.9.9.9', 'HTTP_X_FORWARDED_PROTO' => 'https']);

        $this->assertSame('10.1.1.1', $result['remote']);
        $this->assertTrue($result['https']);

        $result = self::web(['REMOTE_ADDR' => '10.1.1.1', 'HTTP_X_FORWARDED_FOR' => '9.9.9.9'], ['TRUSTED_PROXIES' => []]);

        $this->assertSame('10.1.1.1', $result['remote']);
        $this->assertFalse($result['https']);
    }

    public function testNativeHttpsAlwaysHonoured() {
        $this->assertTrue(self::trusted(['REMOTE_ADDR' => '9.9.9.9', 'HTTPS' => 'on'])['https']);
        $this->assertFalse(self::trusted(['REMOTE_ADDR' => '9.9.9.9', 'HTTPS' => 'off'])['https']);
    }

    public function testTrustedProxyForwardsClientIp() {
        $result = self::trusted(['REMOTE_ADDR' => '10.1.1.1', 'HTTP_X_FORWARDED_FOR' => '9.9.9.9', 'HTTP_X_FORWARDED_PROTO' => 'HTTPS']);

        $this->assertSame('9.9.9.9', $result['remote']);
        $this->assertTrue($result['https']);
    }

    public function testForwardedForIsWalkedRightToLeft() {
        $cases = [
            'proxy chain' => ['9.9.9.9, 10.2.2.2', '9.9.9.9'],
            'spoofed left value ignored' => ['5.5.5.5, 9.9.9.9', '9.9.9.9'],
            'spoofed left value behind proxy chain' => ['5.5.5.5,9.9.9.9,10.3.3.3,10.2.2.2', '9.9.9.9'],
            'all trusted takes leftmost proxy' => ['10.3.3.3, 10.2.2.2', '10.3.3.3'],
            'invalid rightmost keeps proxy' => ['9.9.9.9, garbage', '10.1.1.1'],
            'invalid after trusted keeps last trusted' => ['9.9.9.9, garbage, 10.2.2.2', '10.2.2.2'],
            'invalid left of client is ignored' => ['garbage, 9.9.9.9', '9.9.9.9'],
            'ip with port is invalid' => ['9.9.9.9:1234', '10.1.1.1'],
            'empty entry stops walk' => ['9.9.9.9, , 10.2.2.2', '10.2.2.2'],
            'empty header' => ['', '10.1.1.1'],
            'ipv6 client' => ['2001:4860::8888', '2001:4860::8888'],
            'ipv6 proxy in chain' => ['9.9.9.9, 2001:db8::5', '9.9.9.9'],
        ];

        foreach ($cases as $label => list($header, $expected)) {
            $this->assertSame($expected, self::trusted(['REMOTE_ADDR' => '10.1.1.1', 'HTTP_X_FORWARDED_FOR' => $header])['remote'], $label);
        }
    }

    public function testIpv6TrustedProxy() {
        $result = self::trusted(['REMOTE_ADDR' => '2001:db8::1', 'HTTP_X_FORWARDED_FOR' => '9.9.9.9', 'HTTP_X_FORWARDED_PROTO' => 'https']);

        $this->assertSame('9.9.9.9', $result['remote']);
        $this->assertTrue($result['https']);
    }

    public function testUntrustedSourceHeadersAreIgnored() {
        $result = self::trusted(['REMOTE_ADDR' => '9.9.9.9', 'HTTP_X_FORWARDED_FOR' => '10.1.1.1', 'HTTP_X_FORWARDED_PROTO' => 'https']);

        $this->assertSame('9.9.9.9', $result['remote']);
        $this->assertFalse($result['https']);
        $this->assertSame('http://shop.example.com/member/line-login', $result['url']);
    }

    public function testTrustedProxyWithoutForwardedForKeepsProxyIp() {
        $result = self::trusted(['REMOTE_ADDR' => '10.1.1.1', 'HTTP_X_FORWARDED_PROTO' => 'http']);

        $this->assertSame('10.1.1.1', $result['remote']);
        $this->assertFalse($result['https']);
    }

    public function testSingleTrustedProxyAsString() {
        $result = self::web(['REMOTE_ADDR' => '127.0.0.1', 'HTTP_X_FORWARDED_FOR' => '9.9.9.9'], ['TRUSTED_PROXIES' => '127.0.0.1']);

        $this->assertSame('9.9.9.9', $result['remote']);
    }

    public function testGetUrlUsesHostHeaderWithoutBaseUrl() {
        $this->assertSame('http://evil.com/member/line-login', self::web(['REMOTE_ADDR' => '9.9.9.9', 'HTTP_HOST' => 'evil.com'])['url']);
        $this->assertSame('https://evil.com/member/line-login', self::web(['REMOTE_ADDR' => '9.9.9.9', 'HTTP_HOST' => 'evil.com', 'HTTP_X_FORWARDED_PROTO' => 'https'], ['BASE_URL' => null])['url']);
    }

    public function testGetUrlPrefersBaseUrl() {
        $result = self::trusted(['REMOTE_ADDR' => '9.9.9.9', 'HTTP_HOST' => 'evil.com', 'HTTP_X_FORWARDED_PROTO' => 'https']);
        $this->assertSame('http://evil.com/member/line-login', $result['url']);

        $result = self::web(['REMOTE_ADDR' => '9.9.9.9', 'HTTP_HOST' => 'evil.com'], ['BASE_URL' => 'https://shop.example.com']);
        $this->assertSame('https://shop.example.com/member/line-login', $result['url']);

        $result = self::web(['REMOTE_ADDR' => '9.9.9.9', 'HTTP_HOST' => 'shop.example.com', 'HTTPS' => 'on'], ['BASE_URL' => null]);
        $this->assertSame('https://shop.example.com/member/line-login', $result['url']);

        $result = self::web(['REMOTE_ADDR' => '9.9.9.9', 'HTTP_HOST' => 'shop.example.com'], ['BASE_URL' => '']);
        $this->assertSame('http://shop.example.com/member/line-login', $result['url']);
    }

}
