<?php

namespace Tests\Unit;

use matrix\db\Criteria;
use matrix\db\column\Integer;
use matrix\db\column\Text;
use matrix\db\column\Timestamp;
use matrix\db\criterion\Version;
use matrix\db\pgsql\Dialect;
use matrix\db\Table;
use PHPUnit\Framework\TestCase;

class DbCriteriaTest extends TestCase {

    private $table;

    protected function setUp(): void {
        $this->table = new Table('t_item');
        $this->table->name('Item');
        $this->table->add('title', Text::class);
        $this->table->add('qty', Integer::class);
    }

    private function sql($criterion) {
        return $criterion->make(new Dialect());
    }

    private function values($criterion) {
        $statement = new class {
            public $bound = [];

            public function bindValue($index, $value, $type) {
                $this->bound[$index] = [$value, $type];
            }
        };

        $bindings = $criterion->bind($statement, []);

        $this->assertSame($bindings, array_values(array_column($statement->bound, 0)));
        $this->assertSame($bindings ? range(1, count($bindings)) : [], array_keys($statement->bound));

        return $bindings;
    }

    /**
     * @dataProvider operators
     */
    public function testHelperOperators($method, $args, $sql, $values) {
        $criterion = $this->table->title->{$method}(...$args);

        $this->assertSame($sql, $this->sql($criterion));
        $this->assertSame($values, $this->values($criterion));
    }

    public function operators() {
        return [
            ['equal', ['a'], '_.title = ?', ['a']],
            ['notEqual', ['a'], '_.title <> ?', ['a']],
            ['greaterThan', ['a'], '_.title > ?', ['a']],
            ['greaterThanOrEqual', ['a'], '_.title >= ?', ['a']],
            ['lessThan', ['a'], '_.title < ?', ['a']],
            ['lessThanOrEqual', ['a'], '_.title <= ?', ['a']],
            ['between', ['a', 'b'], '_.title BETWEEN ? AND ?', ['a', 'b']],
            ['notBetween', ['a', 'b'], '_.title NOT BETWEEN ? AND ?', ['a', 'b']],
            ['like', ['%a%'], '_.title LIKE ?', ['%a%']],
            ['like', ['%a%', true], 'LOWER(_.title) LIKE LOWER(?)', ['%a%']],
            ['notLike', ['%a%'], '_.title NOT LIKE ?', ['%a%']],
            ['notLike', ['%a%', true], 'LOWER(_.title) NOT LIKE LOWER(?)', ['%a%']],
            ['isNull', [], '_.title IS NULL', []],
            ['notNull', [], '_.title IS NOT NULL', []],
            ['in', [[]], '1 <> 1', []],
            ['in', [['a']], '_.title = ?', ['a']],
            ['in', ['a', 'b'], '_.title IN (?,?)', ['a', 'b']],
            ['in', [['a', 'b']], '_.title IN (?,?)', ['a', 'b']],
            ['notIn', [['a']], '_.title <> ?', ['a']],
            ['notIn', ['a', 'b'], '_.title NOT IN (?,?)', ['a', 'b']],
            ['notIn', [[]], '1 = 1', []],
            ['overlap', [1, 2], "_.title && STRING_TO_ARRAY(?, ',')::INTEGER[]", ['1,2']],
        ];
    }

    public function testValuesAreConvertedByColumnType() {
        $this->assertSame([7, 8], $this->values($this->table->qty->in(['7', '8x'])));
    }

    public function testAndOrChaining() {
        $qty = $this->table->qty;

        $this->assertSame('(_.qty > ? AND _.qty < ?)', $this->sql($qty->greaterThan(1)->lessThan(9)));
        $this->assertSame('(_.qty = ? OR _.qty = ?)', $this->sql($qty->equal(1)->or()->equal(2)));

        $mixed = $qty->equal(1)->or()->equal(2)->and()->lessThan(5);

        $this->assertSame('((_.qty = ? OR _.qty = ?) AND _.qty < ?)', $this->sql($mixed));
        $this->assertSame([1, 2, 5], $this->values($mixed));
    }

    public function testSecondOperationWithoutConnectorIsAnd() {
        $criterion = $this->table->qty->equal(1)->or()->equal(2)->notNull();

        $this->assertSame('((_.qty = ? OR _.qty = ?) AND _.qty IS NOT NULL)', $this->sql($criterion));
    }

    public function testUnsupportedChainedOperationThrows() {
        $this->expectExceptionMessage('Unsupported operation.');

        $this->table->qty->equal(1)->drop();
    }

    public function testCreateFromArray() {
        $criteria = Criteria::create($this->table, ['title' => 'a', 'qty' => [1, 2], 'id' => null, 'unknown' => 'x', $this->table->qty->lessThan(3)]);

        $this->assertSame('(_.title = ? AND _.qty IN (?,?) AND _.id IS NULL AND _.qty < ?)', $this->sql($criteria));
        $this->assertSame(['a', 1, 2, 3], $this->values($criteria));
        $this->assertSame(4, $criteria->count());
    }

    public function testEmptyCriteriaMakesFalse() {
        $this->assertFalse($this->sql(Criteria::create($this->table, [])));
        $this->assertFalse($this->sql(Criteria::createOr()));
    }

    public function testNestedOrInsideAnd() {
        $criteria = Criteria::createAnd(Criteria::createOr($this->table->title->equal('a'), $this->table->title->equal('b')), $this->table->qty->equal(1));

        $this->assertSame('((_.title = ? OR _.title = ?) AND _.qty = ?)', $this->sql($criteria));
    }

    public function testPrependedCriteriaBindFirst() {
        $criteria = Criteria::createAnd($this->table->title->equal('where'));
        $criteria->prepend(Criteria::createAnd($this->table->title->equal('join')));

        $this->assertSame(['join', 'where'], $this->values($criteria));
        $this->assertSame(2, $criteria->count());
    }

    public function testLanguageAppliesToMultilingualColumn() {
        $this->table->add('name', Text::class)->multilingual(true);

        $criteria = Criteria::createAnd($this->table->name->equal('a'));

        $this->assertSame('(_.name__tw = ?)', $this->sql($criteria));
        $this->assertSame('(_.name__en = ?)', $this->sql($criteria->with('en')));
        $this->assertSame('(_.name__en = ?)', $this->sql($criteria->with(null)));
    }

    public function testEnableAndDisableTimeFiltersOnlyWhenRequested() {
        $this->table->add('enable_time', \matrix\db\column\EnableTime::class);
        $this->table->add('disable_time', \matrix\db\column\DisableTime::class);

        $this->assertFalse($this->sql(Criteria::create($this->table, [])));

        $criteria = Criteria::create($this->table, [], true);

        $this->assertSame('((_.enable_time IS NOT NULL AND _.enable_time <= ?) AND (_.disable_time IS NULL OR _.disable_time > ?))', $this->sql($criteria));

        foreach ($this->values($criteria) as $value) {
            $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/', $value);
        }
    }

    public function testVersionCriterion() {
        $criterion = new Version('3');

        $this->assertSame('__version__ = ?', $this->sql($criterion));
        $this->assertSame([3], $this->values($criterion));

        $this->expectExceptionMessage('Unsupported operation.');

        $criterion->with('tw');
    }

    public function testClosureConditionsAreApplied() {
        $criteria = Criteria::create($this->table, function ($table) {
            return [$table->qty->greaterThan(1)];
        });

        $this->assertSame('(_.qty > ?)', $this->sql($criteria));
    }

    public function testMatchAllNotInKeepsOrMatchingEverything() {
        $criteria = Criteria::createOr($this->table->qty->notIn([]), $this->table->title->equal('a'));

        $this->assertNotSame('(_.title = ?)', $this->sql($criteria));
    }

}
