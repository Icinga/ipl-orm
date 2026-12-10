<?php

namespace ipl\Tests\Orm;

use ipl\Orm\Behavior\Binary;
use ipl\Orm\Exception\ValueConversionException;
use ipl\Orm\Query;
use ipl\Sql\Connection;
use ipl\Stdlib\Filter\Condition;
use ipl\Stdlib\Filter\Equal;
use ipl\Stdlib\Filter\Like;
use ipl\Stdlib\Filter\Unlike;
use UnexpectedValueException;

class BinaryTest extends \PHPUnit\Framework\TestCase
{
    protected const TEST_BINARY_VALUE = 'value';

    protected const TEST_HEX_VALUE = '76616c7565';

    protected const TEST_COLUMN = 'column';

    public function testRetrievePropertyReturnsVanillaValueIfAdapterIsNotPostgreSQL(): void
    {
        $this->assertSame(
            static::TEST_BINARY_VALUE,
            $this->behavior()->retrieveProperty(static::TEST_BINARY_VALUE, static::TEST_COLUMN)
        );
    }

    public function testRetrievePropertyReturnsStreamContentsIfAdapterIsPostgreSQL(): void
    {
        $stream = fopen('php://temp', 'r+');
        fputs($stream, static::TEST_BINARY_VALUE);
        rewind($stream);

        $this->assertSame(
            static::TEST_BINARY_VALUE,
            $this->behavior(true)->retrieveProperty($stream, static::TEST_COLUMN)
        );
    }

    public function testRetrievePropertyRewindsAStreamIfAdapterIsPostgreSQL(): void
    {
        $stream = fopen('php://temp', 'r+');
        fputs($stream, static::TEST_BINARY_VALUE);
        rewind($stream);

        $this->assertSame(
            static::TEST_BINARY_VALUE,
            $this->behavior(true)->retrieveProperty($stream, static::TEST_COLUMN)
        );
        $this->assertSame(
            static::TEST_BINARY_VALUE,
            $this->behavior(true)->retrieveProperty($stream, static::TEST_COLUMN)
        );
    }

    public function testPersistPropertyReturnsVanillaValueIfAdapterIsNotPostgreSQL(): void
    {
        $this->assertSame(
            static::TEST_BINARY_VALUE,
            $this->behavior()->persistProperty(static::TEST_BINARY_VALUE, static::TEST_COLUMN)
        );
    }

    public function testPersistPropertyReturnsByteaHexStringIfAdapterIsPostgreSQL(): void
    {
        $this->assertSame(
            sprintf('\\x%s', static::TEST_HEX_VALUE),
            $this->behavior(true)->persistProperty(static::TEST_BINARY_VALUE, static::TEST_COLUMN)
        );
    }

    public function testRewriteConditionTransformsHexStringToBinaryIfAdapterIsNotPostgreSQL(): void
    {
        $c = $this->condition();

        $this->behavior()->rewriteCondition($c);
        $this->assertSame(static::TEST_BINARY_VALUE, $c->getValue());
    }

    public function testRewriteConditionTransformsHexStringToByteaHexStringIfAdapterIsPostgreSQL(): void
    {
        $c = $this->condition();

        $this->behavior(true)->rewriteCondition($c);
        $this->assertSame(
            sprintf('\\x%s', static::TEST_HEX_VALUE),
            $c->getValue()
        );
    }

    public function testPersistPropertyTransformsEachValueOfAListIfAdapterIsPostgreSQL(): void
    {
        $this->assertSame(
            [sprintf('\\x%s', static::TEST_HEX_VALUE), '\\x2a'],
            $this->behavior(true)->persistProperty([static::TEST_BINARY_VALUE, '*'], static::TEST_COLUMN),
        );
    }

    public function testPersistPropertyReturnsByteaHexStringForStringWithWildcardIfAdapterIsPostgreSQL(): void
    {
        $this->assertSame(
            sprintf('\\x%s', bin2hex('C:\\100%*')),
            $this->behavior(true)->persistProperty('C:\\100%*', static::TEST_COLUMN),
        );
    }

    public function testRewriteConditionEscapesLikePatternIfAdapterIsPostgreSQL(): void
    {
        $c = $this->condition("C:\\100%*\x00\xff", Like::class);

        $this->behavior(true)->rewriteCondition($c);
        $this->assertSame('C:\\134100\\%*\\000\\377', $c->getValue());
    }

    public function testRewriteConditionEscapesUnlikePatternIfHexFiltersAreDisabled(): void
    {
        $c = $this->condition('caf%*', Unlike::class);

        (new Binary([static::TEST_COLUMN], hexFilters: false))
            ->setQuery((new Query())->setDb(new Connection(['db' => 'pgsql'])))
            ->rewriteCondition($c);
        $this->assertSame('caf\\%*', $c->getValue());
    }

    public function testRewriteConditionKeepsLikePatternIfAdapterIsNotPostgreSQL(): void
    {
        $c = $this->condition("C:\\100%*\x00", Like::class);

        $this->behavior()->rewriteCondition($c);
        $this->assertSame("C:\\100%*\x00", $c->getValue());
    }

    public function testRewriteConditionKeepsValueOfExactConditionWithWildcard(): void
    {
        $c = $this->condition('100%*');
        $c->setValue(sprintf('\\x%s', bin2hex('100%*')));

        $this->behavior(true)->rewriteCondition($c);
        $this->assertSame(sprintf('\\x%s', bin2hex('100%*')), $c->getValue());
    }

    public function testRewriteConditionTransformsEachHexStringOfAList(): void
    {
        $c = $this->condition([static::TEST_HEX_VALUE, 'text']);

        $this->behavior()->rewriteCondition($c);
        $this->assertSame([static::TEST_BINARY_VALUE, 'text'], $c->getValue());
    }

    public function testRewriteConditionTransformsUuidWithDashes(): void
    {
        $c = $this->condition('0f3b6a1e-5d2c-4b8a-9e7f-1a2b3c4d5e6f');

        $this->behavior(true)->rewriteCondition($c);
        $this->assertSame('\\x0f3b6a1e5d2c4b8a9e7f1a2b3c4d5e6f', $c->getValue());
    }

    public function testRewriteConditionKeepsOddNumberOfHexDigits(): void
    {
        $c = $this->condition('abc');

        $this->behavior()->rewriteCondition($c);
        $this->assertSame('abc', $c->getValue());
    }

    public function testRewriteConditionKeepsHexStringIfHexFiltersAreDisabled(): void
    {
        $c = $this->condition();

        (new Binary([static::TEST_COLUMN], hexFilters: false))
            ->setQuery((new Query())->setDb(new TestConnection()))
            ->rewriteCondition($c);
        $this->assertSame(static::TEST_HEX_VALUE, $c->getValue());
    }

    /**
     * We expect `retrieveProperty()` to return stream contents when the adapter is `PostgreSQL`.
     * Working with streams in other functions is neither expected nor supported.
     */
    public function testPersistPropertyThrowsExceptionIfAdapterIsPostgreSQLAndValueIsResource(): void
    {
        $this->expectException(ValueConversionException::class);
        $this->behavior(true)->persistProperty(fopen('php://temp', 'r'), static::TEST_COLUMN);
    }

    /**
     * @see testPersistPropertyThrowsExceptionIfAdapterIsPostgreSQLAndValueIsResource()
     */
    public function testRewriteConditionThrowsExceptionIfAdapterIsPostgreSQLAndValueIsResource(): void
    {
        $this->expectException(UnexpectedValueException::class);
        $this->behavior(true)->rewriteCondition($this->condition(fopen('php://temp', 'r')));
    }

    protected function behavior(bool $postgres = false): Binary
    {
        return (new Binary([static::TEST_COLUMN]))
            ->setQuery(
                (new Query())
                    ->setDb($postgres ? new Connection(['db' => 'pgsql']) : new TestConnection())
            );
    }

    /**
     * Create a condition on the test column as the filter processor passes it to the behavior
     *
     * @param mixed $value
     * @param class-string<Condition> $class
     *
     * @return Condition
     */
    protected function condition($value = self::TEST_HEX_VALUE, string $class = Equal::class): Condition
    {
        $c = new $class(static::TEST_COLUMN, $value);
        $c->metaData()
            ->set('originalValue', $value)
            ->set('columnName', static::TEST_COLUMN);

        return $c;
    }
}
