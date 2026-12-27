<?php

namespace Tests\Unit;

use PDO;
use matrix\db\column\Boolean;
use matrix\db\column\Color;
use matrix\db\column\CreateDate;
use matrix\db\column\CreateTime;
use matrix\db\column\Creator;
use matrix\db\column\CreatorAddress;
use matrix\db\column\Date;
use matrix\db\column\DisableTime;
use matrix\db\column\Double;
use matrix\db\column\Email;
use matrix\db\column\EnableTime;
use matrix\db\column\File;
use matrix\db\column\FormNumber;
use matrix\db\column\Html;
use matrix\db\column\Id;
use matrix\db\column\Image;
use matrix\db\column\Integer;
use matrix\db\column\ModifiedDate;
use matrix\db\column\ModifiedTime;
use matrix\db\column\Modifier;
use matrix\db\column\ModifierAddress;
use matrix\db\column\Password;
use matrix\db\column\Place;
use matrix\db\column\Ranking;
use matrix\db\column\Text;
use matrix\db\column\Textarea;
use matrix\db\column\Time;
use matrix\db\column\Timestamp;
use matrix\db\column\Url;
use matrix\db\Table;
use PHPUnit\Framework\TestCase;

class DbColumnTest extends TestCase {

    private function column($class, $name = 'c') {
        $table = new Table('t_x');
        $table->name('X');

        $table->add($name, $class);

        return $table->{$name};
    }

    /**
     * @dataProvider conversions
     */
    public function testConvert($class, $input, $expected) {
        $this->assertSame($expected, $this->column($class)->convert($input));
    }

    public function conversions() {
        return [
            [Text::class, 12, '12'],
            [Integer::class, '42abc', 42],
            [Integer::class, '2147483647', 2147483647],
            [Integer::class, '2147483648', null],
            [Integer::class, '-2147483649', null],
            [Double::class, '1.5', 1.5],
            [Boolean::class, 'false', false],
            [Boolean::class, 'on', true],
            [Boolean::class, 0, false],
            [Date::class, '2024-02-29', '2024-02-29'],
            [File::class, ['a.png', 'b.png'], 'a.png,b.png'],
            [File::class, 'a.png', 'a.png'],
        ];
    }

    public function testDateTimeConvertsTimestampsWithColumnPattern() {
        $time = mktime(13, 5, 9, 2, 29, 2024);

        $this->assertSame('2024-02-29', $this->column(Date::class)->convert($time));
        $this->assertSame('13:05', $this->column(Time::class)->convert($time));
        $this->assertSame('2024-02-29 13:05:09', $this->column(Timestamp::class)->convert($time));
    }

    /**
     * @dataProvider types
     */
    public function testPdoTypeAndFormStyle($class, $type, $style) {
        $column = $this->column($class);

        $this->assertSame($type, $column->type());
        $this->assertSame($style, $column->formStyle());
    }

    public function types() {
        return [
            [Boolean::class, PDO::PARAM_BOOL, 'radio'],
            [Color::class, PDO::PARAM_STR, 'color'],
            [CreateDate::class, PDO::PARAM_STR, 'date'],
            [CreateTime::class, PDO::PARAM_STR, 'timestamp'],
            [CreatorAddress::class, PDO::PARAM_STR, 'text'],
            [Date::class, PDO::PARAM_STR, 'date'],
            [DisableTime::class, PDO::PARAM_STR, 'timestamp'],
            [Double::class, PDO::PARAM_STR, 'double'],
            [Email::class, PDO::PARAM_STR, 'email'],
            [EnableTime::class, PDO::PARAM_STR, 'timestamp'],
            [File::class, PDO::PARAM_STR, 'file'],
            [FormNumber::class, PDO::PARAM_STR, 'text'],
            [Html::class, PDO::PARAM_STR, 'html'],
            [Image::class, PDO::PARAM_STR, 'image'],
            [Integer::class, PDO::PARAM_INT, 'integer'],
            [ModifiedDate::class, PDO::PARAM_STR, 'date'],
            [ModifiedTime::class, PDO::PARAM_STR, 'timestamp'],
            [ModifierAddress::class, PDO::PARAM_STR, 'text'],
            [Password::class, PDO::PARAM_STR, 'password'],
            [Place::class, PDO::PARAM_STR, 'place'],
            [Ranking::class, PDO::PARAM_INT, 'integer'],
            [Text::class, PDO::PARAM_STR, 'text'],
            [Textarea::class, PDO::PARAM_STR, 'textarea'],
            [Time::class, PDO::PARAM_STR, 'time'],
            [Url::class, PDO::PARAM_STR, 'url'],
        ];
    }

    public function testValuesPassedByTableOverrideDefaults() {
        $column = $this->column(Text::class);

        $column->formStyle('custom')->required(true);

        $this->assertSame('custom', $column->formStyle());
        $this->assertSame('custom', $column->listStyle());
        $this->assertSame('c', $column->mapping());
        $this->assertSame('table/X.c', $column->i18n());
        $this->assertNull($column->multilingual());
    }

    public function testSpecialColumnsRegisterOnTable() {
        $table = new Table('t_x');
        $table->add('on', EnableTime::class);
        $table->add('off', DisableTime::class);
        $table->add('seq', Ranking::class);

        $this->assertSame('on', $table->enableTime());
        $this->assertSame('off', $table->disableTime());
        $this->assertSame('seq', $table->ranking());
        $this->assertSame('id', $table->id());
    }

    public function testValidateUsesColumnRules() {
        $email = $this->column(Email::class);

        $this->assertTrue($email->validate('someone@example.test'));
        $this->assertSame('email', $email->validate('not-mail'));
        $this->assertTrue($this->column(Text::class)->validate('anything'));
    }

    public function testExplicitValuesSkipSequences() {
        $this->assertSame(5, $this->column(Id::class)->generate(5));
        $this->assertSame(7, $this->column(Ranking::class)->generate(7));
        $this->assertSame(7, $this->column(Ranking::class)->regenerate(7));
        $this->assertSame('A-1', $this->column(FormNumber::class)->generate('A-1'));
    }

    public function testGeneratedDatesUsePatternAndIgnoreInput() {
        foreach ([CreateDate::class, CreateTime::class, ModifiedDate::class, ModifiedTime::class] as $class) {
            $column = $this->column($class);
            $column->pattern('\F\I\X');

            $this->assertSame('FIX', $column->generate('2000-01-01'), $class);
        }

        $this->assertSame('2000-01-01', $this->column(CreateTime::class)->regenerate('2000-01-01'));

        $modified = $this->column(ModifiedTime::class);
        $modified->pattern('\F');

        $this->assertSame('F', $modified->regenerate('2000-01-01'));
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testAuditColumnsWithoutIdentity() {
        define('REMOTE_ADDR', '203.0.113.9');

        $this->assertNull($this->column(Creator::class)->generate(99));
        $this->assertNull($this->column(Modifier::class)->regenerate(99));
        $this->assertSame('203.0.113.9', $this->column(CreatorAddress::class)->generate('x'));
        $this->assertSame('x', $this->column(CreatorAddress::class)->regenerate('x'));
        $this->assertSame('203.0.113.9', $this->column(ModifierAddress::class)->regenerate('x'));
    }

    /**
     * @dataProvider identities
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testAuditColumnsUseSignedInIdentity($constant) {
        define($constant, 31);

        $this->assertSame(31, $this->column(Creator::class)->generate(null));
        $this->assertSame(31, $this->column(Modifier::class)->generate(null));
    }

    public function identities() {
        return [['USER_ID'], ['MEMBER_ID'], ['VENDOR_ID']];
    }

    public function testWrapperDelegatesAndIsReadonly() {
        $table = table('BlockItem', false);
        $table->add('block_title', 'block.title');

        $wrapper = $table->block_title;

        $this->assertTrue($wrapper->isWrapper());
        $this->assertFalse($wrapper->isJunction());
        $this->assertFalse($wrapper->isCounter());
        $this->assertTrue($wrapper->readonly());
        $this->assertTrue($wrapper->required());
        $this->assertSame('table/BlockItem.block_title', $wrapper->i18n());
        $this->assertSame(PDO::PARAM_STR, $wrapper->type());
        $this->assertSame('12', $wrapper->convert(12));
        $this->assertSame('block', $wrapper->alias());
    }

}
