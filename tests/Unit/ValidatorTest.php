<?php

namespace Tests\Unit;

use matrix\web\Attachment;
use PHPUnit\Framework\TestCase;

class ValidatorTest extends TestCase {

    private static function attachment($name, $content) {
        $folder = create_folder(APP_DATA . 'validator');
        $file = tempnam($folder, 'v');

        file_put_contents($file, $content);

        return new Attachment($name, $file);
    }

    private static function png() {
        return base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');
    }

    public function typeCases() {
        return [
            ['array', [], [[], [1]], ['', 'a', 1, null]],
            ['string', [], ['', '1'], [1, [], null, true]],
            ['boolean', [], [true, false, '1', '0', 'true', 'false', 'on', 'off', 'yes', 'no', 1, 0], ['2', 'abc', 2, []]],
            ['integer', [], ['0', '-12', 7, '+3'], ['1.5', '1e3', 'abc', '', '012', []]],
            ['double', [], ['0', '-1.5', '1e3', 2.25, 3], ['abc', '', '1,5', '1.2.3', []]],
            ['email', [], ['wang.xiaoming@example.test', 'a+tag@example.test', "o'brien@example.test"], ['"a,evil@evil.example,b"@example.test', '"a;b"@example.test', '"a b"@example.test', '"a"@example.test', 'a@example.test,b@example.test', 'a@', '@example.test', 'a b@example.test', 'plain', '', "a@example.test\n"]],
            ['ip', [], ['127.0.0.1', '::1', '2001:db8::1'], ['256.0.0.1', '1.2.3', 'localhost', '', "127.0.0.1\n"]],
            ['url', [], ['http://example.test/a?b=1', 'https://127.0.0.1:9/', 'line://ti/p/x'], ['example.test', '//example.test', 'http://', '', 'http://a b', 'javascript://example.test/%0aalert(1)', 'JavaScript://example.test/', 'data://text/html,x', 'vbscript://x/']],
            ['date', [], ['2026-01-31', '2024-02-29'], ['2026-02-29', '2026-13-01', '2026-1-5', '2026/01/31', '', '2026-01-31 00:00']],
            ['date', ['pattern' => 'Y/m'], ['2026/03'], ['2026-03', '2026/3', '2026/13']],
            ['time', [], ['00:00', '23:59'], ['24:00', '9:05', '12:60', '12:00:00', '']],
            ['time', ['pattern' => 'H:i:s'], ['12:00:30'], ['12:00']],
            ['timestamp', [], ['2026-01-31 23:59:59'], ['2026-01-31', '2026-02-30 10:00:00', '2026-01-31T23:59:59', '']],
            ['timestamp', ['pattern' => 'YmdHis'], ['20260131235959'], ['2026-01-31 23:59:59']],
            ['regex', ['pattern' => '/^\d{3}$/D'], ['123'], ['12', '1234', 'abc', "123\n"]],
            ['regex', [], [], ['anything', '']],
            ['tw-id', [], ['A123456789'], ['A123456788', '123456789', '']],
            ['tw-tax-id', [], ['04595257'], ['12345678', '1234567', '']],
            ['integer.min', ['min' => 5], [5, '6', 100], [4, '-1']],
            ['integer.min', [], [-100], []],
            ['integer.max', ['max' => 5], [5, '-6'], [6, '100']],
            ['integer.max', [], [100000], []],
            ['double.min', ['min' => 0], [0, '0.1'], ['-0.1']],
            ['double.min', [], [-1.5], []],
            ['double.max', ['max' => 1.5], ['1.5', 1], ['1.51']],
            ['double.max', [], [99.9], []],
        ];
    }

    /**
     * @dataProvider typeCases
     */
    public function testValidatorAcceptsAndRejects($type, $options, $valid, $invalid) {
        $options['validation'] = $type;

        foreach ($valid as $value) {
            $this->assertTrue(validate($value, $options), "{$type} should accept " . var_export($value, true));
        }

        foreach ($invalid as $value) {
            $this->assertSame($type, validate($value, $options), "{$type} should reject " . var_export($value, true));
        }

        $this->addToAssertionCount(1);
    }

    public function testPipelineReportsFirstFailingType() {
        $options = ['validation' => 'integer|integer.min|integer.max', 'min' => 1, 'max' => 9];

        $this->assertTrue(validate('5', $options));
        $this->assertSame('integer', validate('x', $options));
        $this->assertSame('integer.min', validate('0', $options));
        $this->assertSame('integer.max', validate('10', $options));
    }

    public function testStringSpecificationAndEmptySpecification() {
        $this->assertSame('email', validate('nope', 'string|email'));
        $this->assertTrue(validate('a@example.test', '|string||email|'));
        $this->assertTrue(validate('anything', null));
        $this->assertTrue(validate('anything', ''));
        $this->assertTrue(validate('anything', []));
        $this->assertTrue(validate('anything', ['validation' => null]));
    }

    public function testClosureValidationReceivesValueAndOptions() {
        $options = ['limit' => 3, 'validation' => function ($value, $options) {
            return strlen($value) <= $options['limit'] ? true : 'too-long';
        }];

        $this->assertTrue(validate('abc', $options));
        $this->assertSame('too-long', validate('abcd', $options));
    }

    public function testFileValidatorChecksMimeTypeOfAttachments() {
        $text = self::attachment('note.txt', 'hello');
        $image = self::attachment('dot.png', self::png());

        $this->assertTrue(validate($text, 'file'));
        $this->assertTrue(validate([$text, $image], 'file'));
        $this->assertTrue(validate($text, ['validation' => 'file', 'mimeType' => 'text\/plain']));
        $this->assertSame('file', validate([$text, $image], ['validation' => 'file', 'mimeType' => 'text\/plain']));
        $this->assertTrue(validate([], 'file'));
    }

    public function testImageValidatorOnlyAcceptsImages() {
        $text = self::attachment('fake.png', 'not really a png');
        $image = self::attachment('dot.png', self::png());
        $svg = self::attachment('icon.svg', '<svg xmlns="http://www.w3.org/2000/svg"/>');

        $this->assertTrue(validate($image, 'image'));
        $this->assertTrue(validate($svg, 'image'));
        $this->assertSame('image', validate($text, 'image'));
        $this->assertSame('image', validate([$image, $text], 'image'));
        $this->assertSame('image', validate($svg, ['validation' => 'image', 'mimeType' => 'image\/png']));
    }

    public function arrayInputTypes() {
        return [['date'], ['time'], ['timestamp'], ['regex'], ['tw-id'], ['tw-tax-id'], ['domain']];
    }

    /**
     * @dataProvider arrayInputTypes
     */
    public function testArrayInputIsRejectedWithoutError($type) {
        $this->assertSame($type, validate(['x'], ['validation' => $type, 'pattern' => $type === 'regex' ? '/x/' : null]));
    }

}
