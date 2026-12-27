<?php

namespace Tests\Unit;

use matrix\utility\Func;
use PHPUnit\Framework\TestCase;

class FnHttpsStream {

    public static $urls = [];

    public $context;

    public function stream_open($path, $mode, $options, &$opened) {
        self::$urls[] = $path;

        return true;
    }

    public function stream_read($count) {
        return '';
    }

    public function stream_eof() {
        return true;
    }

    public function stream_stat() {
        return [];
    }

}

class FnTest extends TestCase {

    public function chineseNumbers() {
        return [
            [0, '零'], ['abc', '零'], [5, '五'], [10, '一十'], [11, '一十一'], ['12abc', '一十二'],
            [100, '一百'], [101, '一百零一'], [110, '一百一十'], [1001, '一千零一'], [1010, '一千零一十'],
            [10000, '一萬'], [10001, '一萬零一'], [10010, '一萬零一十'], [105000, '一十萬零五千'],
            [1050000, '一百零五萬'], [10000001, '一千萬零一'], [100000000, '一億'], [100000001, '一億零一'],
            [120000000, '一億二千萬'], [1000000000000, '一兆'], [1000000000001, '一兆零一'],
            [12345678901234567, '一京二千三百四十五兆六千七百八十九億零一百二十三萬四千五百六十七'],
            [-20, '負二十'],
        ];
    }

    /**
     * @dataProvider chineseNumbers
     */
    public function testChineseNumber($input, $expected) {
        $this->assertSame($expected, Func::chinese_number($input));
    }

    public function testChineseNumberKeepsTenThousandGroupAfterHundredMillion() {
        $this->assertSame('一億零一萬', Func::chinese_number(100010000));
        $this->assertSame('一十億零一萬', Func::chinese_number(1000010000));
    }

    public function testChineseNumberKeepsPrecisionForSixteenDigits() {
        $this->assertSame('九千九百九十九兆九千九百九十九億九千九百九十九萬九千九百九十九', Func::chinese_number(9999999999999999));
    }

    public function testGetDistance() {
        $this->assertSame(0.0, Func::get_distance(121.5, 25.0, 121.5, 25.0));
        $this->assertEqualsWithDelta(111.19, Func::get_distance(0, 0, 0, 1), 0.2);
        $this->assertEqualsWithDelta(111.19, Func::get_distance(0, 0, 1, 0), 0.2);
        $this->assertEqualsWithDelta(20015.1, Func::get_distance(0, 0, 180, 0), 40);

        $there = Func::get_distance(121.5170, 25.0478, 120.3022, 22.6394);

        $this->assertEqualsWithDelta(295, $there, 5);
        $this->assertSame($there, Func::get_distance(120.3022, 22.6394, 121.5170, 25.0478));
        $this->assertSame(round($there, 3), $there);
    }

    public function testExtractUrl() {
        $text = '看這裡 https://example.test/a?x=1&amp;y=2，以及 <a href="http://example.test/b#top">連結</a>。'
            . ' 再一次 https://example.test/a?x=1&y=2. ftp://example.test/no';

        $this->assertSame(['https://example.test/a?x=1&y=2', 'http://example.test/b#top'], Func::extract_url($text));
        $this->assertSame([], Func::extract_url('沒有網址'));
    }

    public function testIsTwIdAcceptsEveryRegionLetterWithItsCheckDigit() {
        $codes = [
            'A' => 10, 'B' => 11, 'C' => 12, 'D' => 13, 'E' => 14, 'F' => 15, 'G' => 16, 'H' => 17, 'I' => 34,
            'J' => 18, 'K' => 19, 'L' => 20, 'M' => 21, 'N' => 22, 'O' => 35, 'P' => 23, 'Q' => 24, 'R' => 25,
            'S' => 26, 'T' => 27, 'U' => 28, 'V' => 29, 'W' => 32, 'X' => 30, 'Y' => 31, 'Z' => 33,
        ];

        foreach ($codes as $letter => $code) {
            $body = '23456789';
            $sum = intdiv($code, 10) + ($code % 10) * 9;

            foreach ([8, 7, 6, 5, 4, 3, 2, 1] as $i => $weight) {
                $sum += $body[$i] * $weight;
            }

            $valid = (10 - $sum % 10) % 10;

            for ($digit = 0; $digit < 10; $digit++) {
                $id = "{$letter}{$body}{$digit}";

                $this->assertSame($digit === $valid, Func::is_tw_id($id), $id);
                $this->assertSame($digit === $valid, Func::is_tw_id(strtolower($id)), $id);
            }
        }
    }

    public function testIsTwIdRejectsBadFormat() {
        foreach (['', 'A12345678', 'A1234567890', '1123456789', 'AA23456789', 'A323456789', ' A123456789', 'Ａ123456789'] as $id) {
            $this->assertFalse(Func::is_tw_id($id), $id);
        }
    }

    public function testIsTwTaxId() {
        foreach (['04595257', '10458574', '10458575', '12345675'] as $id) {
            $this->assertTrue(Func::is_tw_tax_id($id), $id);
        }

        foreach (['12345678', '04595258', '0459525', '045952570', 'A4595257', '', '0459-257'] as $id) {
            $this->assertFalse(Func::is_tw_tax_id($id), $id);
        }
    }

    public function testBreadcrumbsFromLeafToRoot() {
        $menus = [
            'shop' => ['parent' => null],
            'order' => ['parent' => 'shop', 'pattern' => 'order/{{ id }}'],
            'order/item' => ['parent' => 'order'],
        ];
        $list = [null, ['.title' => '訂單 A', 'id' => 7], null];

        $this->assertSame([
            ['parent' => null, 'path' => 'shop'],
            ['parent' => 'shop', 'pattern' => 'order/{{ id }}', 'subtitle' => '訂單 A', 'path' => 'order/7'],
            ['parent' => 'order', 'path' => 'order/item'],
        ], Func::breadcrumbs($menus, 'order/item', $list));
    }

    public function testBreadcrumbsRepeatsRankingMenuForEveryLevelOfData() {
        $menus = [
            'shop' => ['parent' => null],
            'category' => ['parent' => 'shop', 'ranking' => 100, 'pattern' => 'category/{{ id }}'],
        ];
        $list = [null, ['.title' => '上層', 'id' => 1], ['.title' => '下層', 'id' => 2]];
        $result = Func::breadcrumbs($menus, 'category', $list);

        $this->assertSame(['category', 'category/1', 'category/2'], array_column($result, 'path'));
        $this->assertSame(['上層', '下層'], array_column($result, 'subtitle'));
        $this->assertCount(4, $result);
        $this->assertArrayNotHasKey('path', $result[0]);
    }

    public function testBreadcrumbsWithoutNodeIsEmpty() {
        $this->assertSame([], Func::breadcrumbs([], null, []));
    }

    public function testMenuTreeNestsRankedMenusAndKeepsOrphansAtRoot() {
        $tree = Func::menu_tree([
            'a' => ['parent' => null, 'ranking' => 1],
            'b' => ['parent' => 'a', 'ranking' => 1],
            'c' => ['parent' => 'b', 'ranking' => 1],
            'orphan' => ['parent' => 'gone', 'ranking' => 1],
            'zero' => ['parent' => null, 'ranking' => 0],
            'action' => ['parent' => 'a'],
        ]);

        $this->assertSame(['a', 'orphan'], array_keys($tree));
        $this->assertSame(['b'], array_keys($tree['a']['nodes']));
        $this->assertSame(['c'], array_keys($tree['a']['nodes']['b']['nodes']));
    }

    public function testMenuTreeHandlesChildDeclaredBeforeParent() {
        $tree = Func::menu_tree([
            'child' => ['parent' => 'root', 'ranking' => 1],
            'root' => ['parent' => null, 'ranking' => 1],
        ]);

        $this->assertSame(['root'], array_keys($tree));
        $this->assertSame(['child'], array_keys($tree['root']['nodes']));
    }

    public function testLoadMenuTagsEntriesWithTheirTranslationKey() {
        $menus = Func::load_menu(['common', 'member']);

        $this->assertSame('menu/common.system', $menus['system']['i18n']);
        $this->assertNull($menus['system']['parent']);

        $member = load_resource('menu/member.php');
        $first = array_keys($member)[0];

        $this->assertSame("menu/member.{$first}", $menus[$first]['i18n']);
        $this->assertSame([], Func::load_menu([]));
    }

    public function testPasswordHashAndVerify() {
        $who = ['password' => 'Abc12345'];
        $hash = Func::hash_password($who);

        $this->assertNotSame('Abc12345', $hash);
        $this->assertNotSame($hash, Func::hash_password($who));
        $this->assertTrue(Func::verify_password(['password' => $hash], 'Abc12345'));
        $this->assertFalse(Func::verify_password(['password' => $hash], 'abc12345'));
        $this->assertFalse(Func::verify_password(['password' => $hash], ''));
        $this->assertFalse(Func::verify_password(['password' => $hash], null));
        $this->assertFalse(Func::verify_password(['password' => $hash], ['Abc12345']));
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testCreateEventToken() {
        set_cfg('system.event-secret', 'test-secret');
        set_cfg('system.event-secret-timeout', 60000);

        $before = intval(microtime(true) * 1000);
        list($id, $expires, $hash) = explode('-', Func::create_event_token(42));
        $after = intval(microtime(true) * 1000);

        $this->assertSame('42', $id);
        $this->assertGreaterThanOrEqual($before + 60000, (int) $expires);
        $this->assertLessThanOrEqual($after + 60000, (int) $expires);
        $this->assertSame(strtoupper(hash('sha256', "42:{$expires}:test-secret")), $hash);
    }

    private static function mailOptions($overrides = []) {
        return array_replace(load_cfg('gmail'), [
            'host' => '127.0.0.1',
            'port' => 9,
            'from' => '測試商店',
            'username' => 'noreply@example.test',
            'password' => 'pw',
        ], $overrides);
    }

    public function testCreateMailerConfiguresSmtp() {
        $mailer = Func::create_mailer('a@example.test; b@example.test,c@example.test', '主旨', '<p>內文</p>', self::mailOptions([
            'auth' => 'LOGIN',
            'reply_to' => 'help@example.test, desk@example.test',
        ]));

        $this->assertSame('127.0.0.1', $mailer->Host);
        $this->assertSame(9, $mailer->Port);
        $this->assertSame('smtp', $mailer->Mailer);
        $this->assertTrue($mailer->SMTPAuth);
        $this->assertSame('LOGIN', $mailer->AuthType);
        $this->assertSame('ssl', $mailer->SMTPSecure);
        $this->assertSame('noreply@example.test', $mailer->From);
        $this->assertSame('測試商店', $mailer->FromName);
        $this->assertSame('utf-8', $mailer->CharSet);
        $this->assertSame('text/html', $mailer->ContentType);
        $this->assertSame('主旨', $mailer->Subject);
        $this->assertSame('<p>內文</p>', $mailer->Body);
        $this->assertSame([], $mailer->getToAddresses());
        $this->assertSame(['a@example.test', 'b@example.test', 'c@example.test'], array_column($mailer->getBccAddresses(), 0));
        $this->assertSame(['help@example.test', 'desk@example.test'], array_column($mailer->getReplyToAddresses(), 0));
    }

    public function testCreateMailerWithoutCredentialsOrEncryption() {
        $mailer = Func::create_mailer('a@example.test', 's', 'b', self::mailOptions([
            'username' => null,
            'password' => null,
            'secure' => null,
            'sender' => 'sender@example.test',
        ]));

        $this->assertFalse($mailer->SMTPAuth);
        $this->assertFalse($mailer->SMTPAutoTLS);
        $this->assertSame('', $mailer->SMTPSecure);
        $this->assertSame('sender@example.test', $mailer->From);
        $this->assertSame([], $mailer->getReplyToAddresses());
    }

    public function testTelegramSendsEncodedMessageToBotApi() {
        FnHttpsStream::$urls = [];
        stream_wrapper_unregister('https');

        try {
            $this->assertTrue(stream_wrapper_register('https', FnHttpsStream::class));

            Func::telegram(['bot' => '000:fake', 'group' => '-100'], "<b>訂單</b> a&b=1\n#2");
        } finally {
            stream_wrapper_restore('https');
        }

        $this->assertCount(1, FnHttpsStream::$urls);
        $this->assertStringStartsWith('https://api.telegram.org/bot000:fake/sendMessage?', FnHttpsStream::$urls[0]);

        parse_str(parse_url(FnHttpsStream::$urls[0], PHP_URL_QUERY), $query);

        $this->assertSame(['chat_id' => '-100', 'parse_mode' => 'HTML', 'text' => "<b>訂單</b> a&b=1\n#2"], $query);
    }

}
