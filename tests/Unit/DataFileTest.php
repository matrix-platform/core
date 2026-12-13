<?php

namespace Tests\Unit;

use matrix\utility\DataFile;
use PHPUnit\Framework\TestCase;

class DataFileTest extends TestCase {

    private $subject;
    private $folder;

    protected function setUp(): void {
        $this->subject = new class() {

            use DataFile;

            public function get($name, $token) {
                return $this->getData($name, $token);
            }

            public function remove($name, $token) {
                return $this->removeData($name, $token);
            }

            public function save($name, $data) {
                return $this->saveData($name, $data);
            }

        };

        $this->folder = APP_DATA . 'datafile-test';

        exec('rm -rf ' . escapeshellarg($this->folder) . ' ' . escapeshellarg(APP_DATA . 'victim.json'));
    }

    private static function malformedTokens() {
        return [
            '../victim.json',
            '../../victim.json',
            '/victim.json',
            "../victim.json\0",
            '..',
            '',
            str_repeat('A', 64),
            str_repeat('a', 63),
            str_repeat('a', 65),
            str_repeat('g', 64),
            sha1('legacy'),
            null,
            123,
            ['../victim.json'],
        ];
    }

    private function tokens() {
        return array_map('basename', glob($this->folder . '/*'));
    }

    public function testGetDataRejectsMalformedToken() {
        file_put_contents(APP_DATA . 'victim.json', '{"secret":true}');

        foreach (self::malformedTokens() as $token) {
            $this->assertFalse($this->subject->get('datafile-test', $token), json_encode($token));
        }
    }

    public function testRemoveDataRejectsMalformedToken() {
        file_put_contents(APP_DATA . 'victim.json', '{"secret":true}');

        foreach (self::malformedTokens() as $token) {
            $this->assertFalse($this->subject->remove('datafile-test', $token), json_encode($token));
            $this->assertFileExists(APP_DATA . 'victim.json');
        }
    }

    public function testSaveProducesUnique64HexTokens() {
        $a = $this->subject->save('datafile-test', ['n' => 1]);
        $b = $this->subject->save('datafile-test', ['n' => 1]);

        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $a);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $b);
        $this->assertNotSame($a, $b);
        $this->assertEqualsCanonicalizing([$a, $b], $this->tokens());
    }

    public function testRoundTripKeepsUnicode() {
        $data = ['name' => '王小明', 'items' => [1, 2, 3], 'nested' => ['ok' => true]];
        $token = $this->subject->save('datafile-test', $data);

        $this->assertStringContainsString('王小明', file_get_contents("{$this->folder}/{$token}"));
        $this->assertSame($data, $this->subject->get('datafile-test', $token));
    }

    public function testRemoveDeletesAndReportsResult() {
        $token = $this->subject->save('datafile-test', ['x' => 1]);

        $this->assertTrue($this->subject->remove('datafile-test', $token));
        $this->assertSame([], $this->tokens());
        $this->assertFalse($this->subject->get('datafile-test', $token));
        $this->assertFalse($this->subject->remove('datafile-test', $token));
    }

    public function testUnknownTokenReturnsFalse() {
        $this->assertFalse($this->subject->get('datafile-test', str_repeat('0', 64)));
        $this->assertFalse($this->subject->remove('datafile-test', str_repeat('0', 64)));
    }

    public function testLegacyTokenFileIsNotReadable() {
        mkdir($this->folder, 0700, true);
        $legacy = sha1(uniqid());
        file_put_contents("{$this->folder}/{$legacy}", '{"x":1}');

        $this->assertFalse($this->subject->get('datafile-test', $legacy));
        $this->assertFalse($this->subject->remove('datafile-test', $legacy));
        $this->assertFileExists("{$this->folder}/{$legacy}");
    }

    public function testTrailingNewlineCannotReachOtherFiles() {
        $token = $this->subject->save('datafile-test', ['x' => 1]);

        $this->assertFalse($this->subject->get('datafile-test', "{$token}\n"));
        $this->assertFalse($this->subject->remove('datafile-test', "{$token}\n"));
        $this->assertSame([$token], $this->tokens());
    }

}
