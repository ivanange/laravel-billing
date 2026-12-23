<?php

declare(strict_types=1);

namespace Ivanange\Billing\Support;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\ColumnDefinition;
use LogicException;

/**
 * Columns that hold an app's own keys, of the type set in billing.keys. Only
 * the migrations use this: changing the setting later changes no table.
 */
final class KeyType
{
    /** A column naming the user who did something. */
    public static function user(Blueprint $table, string $column): ColumnDefinition
    {
        return match (self::configured('user')) {
            'uuid' => $table->uuid($column),
            'ulid' => $table->ulid($column),
            default => $table->unsignedBigInteger($column),
        };
    }

    /** The type and id columns of a billable or a payer. */
    public static function morphs(Blueprint $table, string $name, bool $nullable = false): void
    {
        $method = match (self::configured('billable')) {
            'int' => 'numericMorphs',
            'uuid' => 'uuidMorphs',
            'ulid' => 'ulidMorphs',
            // Laravel's own default, e.g. after Schema::morphUsingUuids().
            null => 'morphs',
        };

        $table->{$nullable ? 'nullable'.ucfirst($method) : $method}($name);
    }

    /** @return 'int'|'uuid'|'ulid'|null */
    private static function configured(string $key): ?string
    {
        $type = config("billing.keys.{$key}");

        return match ($type) {
            null, 'int', 'uuid', 'ulid' => $type,
            default => throw new LogicException("billing.keys.{$key} must be int, uuid or ulid."),
        };
    }
}
