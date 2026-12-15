<?php

namespace Illuminate\Database;

use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Query\Grammars\MariaDbGrammar as QueryMariaDbGrammar;
use Illuminate\Database\Query\Grammars\MySqlGrammar as QueryMySqlGrammar;
use Illuminate\Database\Query\Grammars\PostgresGrammar as QueryPostgresGrammar;
use Illuminate\Database\Query\Grammars\SQLiteGrammar as QuerySQLiteGrammar;
use Illuminate\Support\Traits\Macroable;
use ReflectionMethod;
use RuntimeException;

use function count;
use function is_array;
use function is_string;
use function strlen;

abstract class Grammar
{
    use Macroable;

    /**
     * Bounded cache of wrapped column identifiers for stock query grammars.
     *
     * @var array<string, string>
     */
    private static array $wrappedColumnCache = [];

    /**
     * Bounded cache of wrapped table identifiers for stock query grammars.
     *
     * @var array<string, string>
     */
    private static array $wrappedTableCache = [];

    /**
     * The connection used for escaping values.
     *
     * @var \Illuminate\Database\Connection
     */
    protected $connection;

    /**
     * Create a new grammar instance.
     */
    public function __construct(Connection $connection)
    {
        $this->connection = $connection;
    }

    /**
     * Wrap an array of values.
     *
     * @param  array<\Illuminate\Contracts\Database\Query\Expression|string>  $values
     * @return array<string>
     */
    public function wrapArray(array $values)
    {
        return array_map($this->wrap(...), $values);
    }

    /**
     * Wrap a table in keyword identifiers.
     *
     * @param  \Illuminate\Contracts\Database\Query\Expression|string  $table
     * @param  string|null  $prefix
     * @return string
     */
    public function wrapTable($table, $prefix = null)
    {
        if (is_string($table) && ($quote = $this->standardIdentifierQuote()) !== null) {
            $prefix ??= $this->connection->getTablePrefix() ?? '';
            $cacheKey = ($prefix === '' ? $quote : $quote.$prefix."\0").$table;

            if (isset(self::$wrappedTableCache[$cacheKey])) {
                return self::$wrappedTableCache[$cacheKey];
            }

            if (strlen($table) <= 96 && ! str_contains($table, ' ') && ! str_contains($table, $quote) &&
                ($prefix === '' || ! str_contains($prefix, $quote))) {
                if (! str_contains($table, '.')) {
                    $prefixed = $prefix.$table;
                    $wrapped = $prefixed === '*' ? '*' : $quote.$prefixed.$quote;
                } else {
                    $prefixed = substr_replace($table, '.'.$prefix, strrpos($table, '.'), 1);
                    $parts = [];

                    foreach (explode('.', $prefixed) as $segment) {
                        $parts[] = $segment === '*' ? '*' : $quote.$segment.$quote;
                    }

                    $wrapped = implode('.', $parts);
                }

                if (count(self::$wrappedTableCache) < 256) {
                    self::$wrappedTableCache[$cacheKey] = $wrapped;
                }

                return $wrapped;
            }
        }

        if ($this->isExpression($table)) {
            return $this->getValue($table);
        }

        $prefix ??= $this->connection->getTablePrefix();

        // If the table being wrapped has an alias we'll need to separate the pieces
        // so we can prefix the table and then wrap each of the segments on their
        // own and then join these both back together using the "as" connector.
        if (stripos($table, ' as ') !== false) {
            return $this->wrapAliasedTable($table, $prefix);
        }

        // If the table being wrapped has a custom schema name specified, we need to
        // prefix the last segment as the table name then wrap each segment alone
        // and eventually join them both back together using the dot connector.
        if (str_contains($table, '.')) {
            $table = substr_replace($table, '.'.$prefix, strrpos($table, '.'), 1);

            return implode('.', array_map($this->wrapValue(...), explode('.', $table)));
        }

        return $this->wrapValue($prefix.$table);
    }

    /**
     * Wrap a value in keyword identifiers.
     *
     * @param  \Illuminate\Contracts\Database\Query\Expression|string  $value
     * @return string
     */
    public function wrap($value)
    {
        if (is_string($value) && ($quote = $this->standardIdentifierQuote()) !== null) {
            $hasDot = str_contains($value, '.');
            $prefix = $hasDot ? ($this->connection->getTablePrefix() ?? '') : '';
            $cacheKey = ($prefix === '' ? $quote : $quote.$prefix."\0").$value;

            if (isset(self::$wrappedColumnCache[$cacheKey])) {
                return self::$wrappedColumnCache[$cacheKey];
            }

            if (strlen($value) <= 96 && ! str_contains($value, ' ') && ! str_contains($value, '->') &&
                ! str_contains($value, $quote) && ($prefix === '' || ! str_contains($prefix, $quote))) {
                if (! $hasDot) {
                    $wrapped = $value === '*' ? '*' : $quote.$value.$quote;
                } else {
                    $segments = explode('.', $value);
                    $parts = [];

                    foreach ($segments as $index => $segment) {
                        if ($index === 0) {
                            $prefixed = $prefix.$segment;
                            $parts[] = $prefixed === '*' ? '*' : $quote.$prefixed.$quote;
                        } else {
                            $parts[] = $segment === '*' ? '*' : $quote.$segment.$quote;
                        }
                    }

                    $wrapped = implode('.', $parts);
                }

                if (count(self::$wrappedColumnCache) < 512) {
                    self::$wrappedColumnCache[$cacheKey] = $wrapped;
                }

                return $wrapped;
            }
        }

        if ($this->isExpression($value)) {
            return $this->getValue($value);
        }

        // If the value being wrapped has a column alias we will need to separate out
        // the pieces so we can wrap each of the segments of the expression on its
        // own, and then join these both back together using the "as" connector.
        if (stripos($value, ' as ') !== false) {
            return $this->wrapAliasedValue($value);
        }

        // If the given value is a JSON selector we will wrap it differently than a
        // traditional value. We will need to split this path and wrap each part
        // wrapped, etc. Otherwise, we will simply wrap the value as a string.
        if ($this->isJsonSelector($value)) {
            return $this->wrapJsonSelector($value);
        }

        return $this->wrapSegments(explode('.', $value));
    }

    /**
     * Get the identifier quote character for stock query grammars that do not override wrapping.
     */
    private function standardIdentifierQuote(): ?string
    {
        return match ($this::class) {
            QueryMySqlGrammar::class, QueryMariaDbGrammar::class => '`',
            QuerySQLiteGrammar::class, QueryPostgresGrammar::class => '"',
            default => null,
        };
    }

    /**
     * Wrap a value that has an alias.
     *
     * @param  string  $value
     * @return string
     */
    protected function wrapAliasedValue($value)
    {
        $segments = preg_split('/\s+as\s+/i', $value);

        return $this->wrap($segments[0]).' as '.$this->wrapValue($segments[1]);
    }

    /**
     * Wrap a table that has an alias.
     *
     * @param  string  $value
     * @param  string|null  $prefix
     * @return string
     */
    protected function wrapAliasedTable($value, $prefix = null)
    {
        $segments = preg_split('/\s+as\s+/i', $value);

        $prefix ??= $this->connection->getTablePrefix();

        return $this->wrapTable($segments[0], $prefix).' as '.$this->wrapValue($prefix.$segments[1]);
    }

    /**
     * Wrap the given value segments.
     *
     * @param  list<string>  $segments
     * @return string
     */
    protected function wrapSegments($segments)
    {
        $wrapped = [];

        foreach ($segments as $key => $segment) {
            $wrapped[] = $key === 0 && count($segments) > 1
                ? $this->wrapTable($segment)
                : $this->wrapValue($segment);
        }

        return implode('.', $wrapped);
    }

    /**
     * Wrap a single string in keyword identifiers.
     *
     * @param  string  $value
     * @return string
     */
    protected function wrapValue($value)
    {
        if ($value !== '*') {
            return '"'.str_replace('"', '""', $value).'"';
        }

        return $value;
    }

    /**
     * Wrap the given JSON selector.
     *
     * @param  string  $value
     * @return string
     *
     * @throws \RuntimeException
     */
    protected function wrapJsonSelector($value)
    {
        throw new RuntimeException('This database engine does not support JSON operations.');
    }

    /**
     * Determine if the given string is a JSON selector.
     *
     * @param  string  $value
     * @return bool
     */
    protected function isJsonSelector($value)
    {
        return str_contains($value, '->');
    }

    /**
     * Convert an array of column names into a delimited string.
     *
     * @param  array<\Illuminate\Contracts\Database\Query\Expression|string>  $columns
     * @return string
     */
    public function columnize(array $columns)
    {
        $wrapped = [];

        foreach ($columns as $column) {
            $wrapped[] = $this->wrap($column);
        }

        return implode(', ', $wrapped);
    }

    /**
     * Create query parameter place-holders for an array.
     *
     * @param  array<mixed>  $values
     * @return string
     */
    public function parameterize(array $values)
    {
        $count = count($values);

        if ($count > 0 && $this->usesStandardParameterMethods()) {
            foreach ($values as $value) {
                if ($value instanceof Expression) {
                    return implode(', ', array_map($this->parameter(...), $values));
                }
            }

            return $count === 1 ? '?' : str_repeat('?, ', $count - 1).'?';
        }

        return implode(', ', array_map($this->parameter(...), $values));
    }

    /**
     * Check whether ordinary values always compile to the stock placeholder.
     */
    private function usesStandardParameterMethods(): bool
    {
        static $standard = [];

        $class = $this::class;

        if (isset($standard[$class])) {
            return $standard[$class];
        }

        $result = (new ReflectionMethod($class, 'parameter'))->getDeclaringClass()->getName() === self::class &&
            (new ReflectionMethod($class, 'isExpression'))->getDeclaringClass()->getName() === self::class;

        if (count($standard) < 64) {
            $standard[$class] = $result;
        }

        return $result;
    }

    /**
     * Get the appropriate query parameter place-holder for a value.
     *
     * @param  mixed  $value
     * @return string
     */
    public function parameter($value)
    {
        return $this->isExpression($value) ? $this->getValue($value) : '?';
    }

    /**
     * Quote the given string literal.
     *
     * @param  string|array<string>  $value
     * @return string
     */
    public function quoteString($value)
    {
        if (is_array($value)) {
            return implode(', ', array_map([$this, __FUNCTION__], $value));
        }

        return "'$value'";
    }

    /**
     * Escapes a value for safe SQL embedding.
     *
     * @param  string|float|int|bool|null  $value
     * @param  bool  $binary
     * @return string
     */
    public function escape($value, $binary = false)
    {
        return $this->connection->escape($value, $binary);
    }

    /**
     * Determine if the given value is a raw expression.
     *
     * @param  mixed  $value
     * @return bool
     */
    public function isExpression($value)
    {
        return $value instanceof Expression;
    }

    /**
     * Transforms expressions to their scalar types.
     *
     * @param  \Illuminate\Contracts\Database\Query\Expression|string|int|float  $expression
     * @return string|int|float
     */
    public function getValue($expression)
    {
        if ($this->isExpression($expression)) {
            return $this->getValue($expression->getValue($this));
        }

        return $expression;
    }

    /**
     * Get the format for database stored dates.
     *
     * @return string
     */
    public function getDateFormat()
    {
        return 'Y-m-d H:i:s';
    }

    /**
     * Get the grammar's table prefix.
     *
     * @deprecated Use DB::getTablePrefix()
     *
     * @return string
     */
    public function getTablePrefix()
    {
        return $this->connection->getTablePrefix();
    }

    /**
     * Set the grammar's table prefix.
     *
     * @deprecated Use DB::setTablePrefix()
     *
     * @param  string  $prefix
     * @return $this
     */
    public function setTablePrefix($prefix)
    {
        $this->connection->setTablePrefix($prefix);

        return $this;
    }
}
