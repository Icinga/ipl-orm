<?php

namespace ipl\Orm\Behavior;

use BackedEnum;
use InvalidArgumentException;
use ipl\Orm\Contract\PropertyBehavior;
use ipl\Orm\Contract\RewriteFilterBehavior;
use ipl\Orm\Exception\ValueConversionException;
use ipl\Stdlib\Filter;
use ipl\Stdlib\Filter\Condition;
use ipl\Stdlib\Filter\Equal;
use ipl\Stdlib\Filter\Like;
use ipl\Stdlib\Filter\Rule;
use ipl\Stdlib\Filter\Unequal;
use ipl\Stdlib\Filter\Unlike;
use ValueError;

/**
 * Convert backed-enum database values to and from PHP enum instances
 *
 * The enum's backing value (string|int) is stored in the database. On retrieval the raw scalar
 * is converted to the corresponding enum case via {@see BackedEnum::tryFrom()}; on persistence the
 * enum instance is unwrapped back to its backing value. Null is preserved as null in both directions.
 *
 * Equal and unequal filters on the properties, and like and unlike filters without a wildcard, are resolved to the
 * backing values of the enum cases that they match. Case-insensitive filters ignore the case of letters. A filter that
 * matches no case selects no rows, or all rows if it is negated, and does not pass its value to the database, because
 * PostgreSQL rejects a value that is not a label of the enum type. The database matches like and unlike filters with
 * a wildcard. PostgreSQL supports LIKE on enum types only with an operator that the schema defines.
 *
 * ```php
 * $behaviors->add(new EnumCast(Status::class, ['status']));
 * ```
 */
class EnumCast extends PropertyBehavior implements RewriteFilterBehavior
{
    /**
     * The fully qualified class name of the target-backed enum
     *
     * @var class-string<BackedEnum>
     */
    protected string $enum;

    /**
     * Create a new EnumCast behavior
     *
     * @param class-string<BackedEnum> $enum            Fully-qualified class name of the target backed enum
     * @param array<mixed>             $properties      Property names to process, as values
     * @param bool                     $caseInsensitive Whether filters ignore the case of letters
     *
     * @throws InvalidArgumentException If the class is no backed enum
     */
    public function __construct(string $enum, array $properties, protected bool $caseInsensitive = false)
    {
        if (! is_subclass_of($enum, BackedEnum::class)) {
            throw new InvalidArgumentException("$enum must be a BackedEnum");
        }

        $this->enum = $enum;

        parent::__construct($properties);
    }

    /**
     * @param int|string|null $value
     *
     * @return ?BackedEnum
     */
    public function fromDb($value, $key, $_)
    {
        if ($value === null || $value instanceof $this->enum) {
            return $value;
        }

        return $this->enum::tryFrom($value);
    }

    /**
     * @param BackedEnum|int|string|array<BackedEnum|int|string>|null $value A list holds the values for IN
     *
     * @return int|string|array<int|string>|null
     *
     * @throws ValueConversionException
     */
    public function toDb($value, $key, $_)
    {
        if ($value === null) {
            return null;
        }

        if (is_array($value)) {
            return array_map(fn(BackedEnum|int|string $v): int|string => $this->toDb($v, $key, $_), $value);
        }

        if ($value instanceof $this->enum) {
            return $value->value;
        }

        try {
            return $this->enum::from($value)->value;
        } catch (ValueError $e) {
            throw new ValueConversionException(sprintf(
                "%s (key: '%s')",
                $e->getMessage(),
                $key
            ));
        }
    }

    public function rewriteCondition(Condition $condition, $relation = null): ?Rule
    {
        $column = $condition->metaData()->get('columnName');
        if ($column === null || ! isset($this->properties[$column]) || $condition->metaData()->has(static::class)) {
            return null;
        }

        $isLike = $condition instanceof Like || $condition instanceof Unlike;
        $isNegated = $condition instanceof Unequal || $condition instanceof Unlike;
        if (! $isLike && ! $isNegated && ! $condition instanceof Equal) {
            return null;
        }

        $value = $condition->metaData()->get('originalValue');
        if ($isLike && is_string($value) && str_contains($value, '*')) {
            // The database matches patterns. Without a wildcard, like and unlike compare like equal and unequal.
            return null;
        }

        $values = [];
        foreach (is_array($value) ? $value : [$value] as $v) {
            if ($v instanceof $this->enum) {
                $v = $v->value;
            } elseif (! is_string($v) && ! is_int($v)) {
                return null;
            }

            $values[] = $this->caseInsensitive ? mb_strtolower((string) $v) : (string) $v;
        }

        $matches = [];
        foreach ($this->enum::cases() as $case) {
            $caseValue = $this->caseInsensitive ? mb_strtolower((string) $case->value) : (string) $case->value;
            if (in_array($caseValue, $values, true)) {
                $matches[] = $case->value;
            }
        }

        $column = $relation . $column;
        if ($matches === []) {
            // IN requires at least one value, and a value that is no label is an error with PostgreSQL.
            // Like and unlike with only a wildcard check for NOT NULL and NULL, so every row satisfies one of them.
            $rewritten = $isNegated
                ? Filter::any(Filter::like($column, '*'), Filter::unlike($column, '*'))
                : Filter::all(Filter::like($column, '*'), Filter::unlike($column, '*'));
        } else {
            if (count($matches) === 1) {
                $matches = $matches[0];
            }

            $rewritten = $isNegated ? Filter::unequal($column, $matches) : Filter::equal($column, $matches);

            // The filter processor resolves the rewritten condition again, which must not rewrite it once more.
            $rewritten->metaData()->set(static::class, true);
            if ($condition->metaData()->has('forceOptimization')) {
                $rewritten->metaData()->set('forceOptimization', $condition->metaData()->get('forceOptimization'));
            }
        }

        return $rewritten;
    }
}
