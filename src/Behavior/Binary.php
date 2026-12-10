<?php

namespace ipl\Orm\Behavior;

use ipl\Orm\Contract\PropertyBehavior;
use ipl\Orm\Contract\QueryAwareBehavior;
use ipl\Orm\Contract\RewriteFilterBehavior;
use ipl\Orm\Exception\ValueConversionException;
use ipl\Orm\Query;
use ipl\Sql\Adapter\Pgsql;
use ipl\Stdlib\Filter\Condition;
use ipl\Stdlib\Filter\Like;
use ipl\Stdlib\Filter\Unlike;
use UnexpectedValueException;

/**
 * Support hex filters for binary columns and PHP resource (in) / bytea hex format (out) transformation for PostgreSQL
 *
 * Filters on binary columns compare the same bytes with MySQL and PostgreSQL, also with lists of values and with
 * LIKE patterns. Unless hex filters are disabled, a filter value of an even number of hex digits is the hex
 * representation of the bytes to compare. This includes UUIDs with dashes.
 */
class Binary extends PropertyBehavior implements QueryAwareBehavior, RewriteFilterBehavior
{
    /** @var bool Whether the query is using a pgsql adapter */
    protected bool $isPostgres = true;

    /**
     * Create a new Binary behavior
     *
     * @param array<mixed> $properties Property names to process, as values
     * @param bool $hexFilters Whether filter values of hex digits are the hex representation of the bytes to compare.
     *   Disable this for columns that store text as bytes, so that the text a user searches for is compared as is.
     */
    public function __construct(array $properties, protected bool $hexFilters = true)
    {
        parent::__construct($properties);
    }

    public function fromDb($value, $key, $_)
    {
        if (! $this->isPostgres) {
            return $value;
        }

        if ($value !== null) {
            if (is_resource($value)) {
                $content = stream_get_contents($value);
                rewind($value);

                return $content;
            }

            return $value;
        }

        return null;
    }

    /**
     * Transform the given value into the bytea input format for PostgreSQL
     *
     * Strings become bytea hex, also each string of a list for IN. {@see rewriteCondition()} replaces the hex of LIKE
     * patterns.
     *
     * @throws ValueConversionException If value is a resource
     */
    public function toDb($value, $key, $_)
    {
        if (! $this->isPostgres || $value === null) {
            return $value;
        }

        if (is_resource($value)) {
            throw new ValueConversionException(sprintf('Unexpected resource for %s', $key));
        }

        if (is_array($value)) {
            return array_map(fn($v): mixed => is_string($v) ? sprintf('\\x%s', bin2hex($v)) : $v, $value);
        }

        if ($value === '*') {
            /**
             * Support IS (NOT) NULL filter transformation.
             * {@see \ipl\Sql\Compat\FilterProcessor::assemblePredicate()}
             */
            return $value;
        }

        return sprintf('\\x%s', bin2hex($value));
    }

    public function setQuery(Query $query)
    {
        $this->isPostgres = $query->getDb()->getAdapter() instanceof Pgsql;

        return $this;
    }

    public function rewriteCondition(Condition $condition, $relation = null)
    {
        /**
         * TODO(lippserd): Duplicate code because {@see RewriteFilterBehavior}s come after {@see PropertyBehavior}s.
         * {@see \ipl\Orm\Compat\FilterProcessor::requireAndResolveFilterColumns()}
         */
        $column = $condition->metaData()->get('columnName');
        if ($column === null || ! isset($this->properties[$column])) {
            return null;
        }

        $value = $condition->metaData()->get('originalValue');
        if ($this->isPostgres && is_resource($value)) {
            throw new UnexpectedValueException(sprintf('Unexpected resource for %s', $column));
        }

        /**
         * {@see \ipl\Sql\Compat\FilterProcessor::assemblePredicate()} renders {@see Like} and {@see Unlike} as LIKE
         * only if the value has `*`. Every other condition compares exactly.
         */
        if (
            ($condition instanceof Like || $condition instanceof Unlike)
            && is_string($value)
            && str_contains($value, '*')
        ) {
            if ($this->isPostgres) {
                $condition->setValue($this->likeToDb($value));
            }

            return null;
        }

        if (! $this->hexFilters) {
            return null;
        }

        if (! is_array($value)) {
            $bytes = $this->hexToDb($value);
            if ($bytes !== null) {
                $condition->setValue($bytes);
            }

            return null;
        }

        $values = $condition->getValue();
        foreach ($value as $i => $v) {
            $bytes = $this->hexToDb($v);
            if ($bytes !== null) {
                $values[$i] = $bytes;
            }
        }

        $condition->setValue($values);

        return null;
    }

    /**
     * Get the given LIKE pattern in the bytea escape format for PostgreSQL
     *
     * The pattern keeps `*` and `%`, because {@see \ipl\Sql\Compat\FilterProcessor::assemblePredicate()} completes it
     * by replacing `*` with `%` and `%` with `\%`. `\` and bytes outside printable ASCII become octal escapes, so the
     * pattern does not depend on the text encoding and NUL does not end it. `%` gets a `\` prefix, which becomes the
     * `\\%` that the escape format reads as the `\%` that MySQL gets.
     *
     * @param string $pattern LIKE pattern with `*` as wildcard
     *
     * @return string
     */
    protected function likeToDb(string $pattern): string
    {
        $pattern = preg_replace_callback(
            '/[^\x20-\x5B\x5D-\x7E]/',
            fn(array $match): string => sprintf('\\%03o', ord($match[0])),
            $pattern,
        );

        return str_replace('%', '\\%', $pattern);
    }

    /**
     * Get the bytes of the given hex representation in the format of the database
     *
     * Although this code path is also affected by the duplicate behavior evaluation stated in {@see toDb()}, no
     * further adjustments are needed, because binary strings and bytea hex strings are no hex representation.
     *
     * @param mixed $value Filter value
     *
     * @return ?string Raw bytes for MySQL or bytea hex for PostgreSQL, null if the value is no hex representation
     */
    protected function hexToDb(mixed $value): ?string
    {
        if (is_int($value)) {
            $value = (string) $value;
        } elseif (! is_string($value)) {
            return null;
        }

        if (preg_match('/\A[[:xdigit:]]{8}(-[[:xdigit:]]{4}){3}-[[:xdigit:]]{12}\z/', $value)) {
            $value = str_replace('-', '', $value);
        }

        // An odd number of digits is no valid hex representation for hex2bin() and for bytea.
        if (! ctype_xdigit($value) || strlen($value) % 2 !== 0) {
            return null;
        }

        return $this->isPostgres ? sprintf('\\x%s', $value) : hex2bin($value);
    }
}
