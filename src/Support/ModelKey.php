<?php

declare(strict_types=1);

namespace Ivanange\Billing\Support;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/** Checks that a value from outside can be a key of a model before it reaches the database. */
final class ModelKey
{
    /**
     * Column name => type name per connection and table: the schema does not
     * change while the process runs, and search runs on every keystroke.
     *
     * @var array<string, array<string, string>>
     */
    private static array $columns = [];

    /**
     * The value as this model's key, or null when it cannot be one. Comparing
     * a key column with a value of the wrong kind is an error on PostgreSQL
     * (a uuid column against "123", an integer one beyond its range).
     */
    public static function parse(Model $model, string $value): int|string|null
    {
        $value = trim($value);

        if (in_array($model->getKeyType(), ['int', 'integer'], true)) {
            return self::integerKey($value, self::columns($model)[$model->getKeyName()] ?? '');
        }

        $traits = class_uses_recursive($model);

        if (in_array(HasUuids::class, $traits, true) || (self::columns($model)[$model->getKeyName()] ?? '') === 'uuid') {
            return Str::isUuid($value) ? strtolower($value) : null;
        }

        if (in_array(HasUlids::class, $traits, true)) {
            return Str::isUlid($value) ? strtolower($value) : null;
        }

        return $value === '' ? null : $value;
    }

    private static function integerKey(string $value, string $columnType): ?int
    {
        if (! ctype_digit($value)) {
            return null;
        }

        $key = filter_var(ltrim($value, '0') ?: '0', FILTER_VALIDATE_INT);
        // Only PostgreSQL fails on an out-of-range value; elsewhere it just
        // matches nothing. SQLite's "integer" holds 64 bits.
        $max = match ($columnType) {
            'int2', 'smallint' => 32767,
            'int4', 'int' => 2147483647,
            default => PHP_INT_MAX,
        };

        return is_int($key) && $key <= $max ? $key : null;
    }

    /**
     * @return array<string, string> column name => lower-case type name
     */
    public static function columns(Model $model): array
    {
        $connection = $model->getConnection();
        $cacheKey = $connection->getName().'|'.$connection->getTablePrefix().$model->getTable();

        if (! isset(self::$columns[$cacheKey])) {
            $columns = [];
            foreach (Schema::connection($connection->getName())->getColumns($model->getTable()) as $column) {
                $columns[(string) $column['name']] = strtolower((string) $column['type_name']);
            }
            self::$columns[$cacheKey] = $columns;
        }

        return self::$columns[$cacheKey];
    }
}
