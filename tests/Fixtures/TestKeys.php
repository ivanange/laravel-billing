<?php

declare(strict_types=1);

namespace Ivanange\Billing\Tests\Fixtures;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Str;

/**
 * BILLING_TEST_KEYS=uuid (or ulid) runs the suite as an app whose users and
 * billables have such keys. The fixture models take their key type from here.
 */
trait TestKeys
{
    public static function keyType(): string
    {
        return (string) (getenv('BILLING_TEST_KEYS') ?: 'int');
    }

    public static function keyColumn(Blueprint $table): void
    {
        match (self::keyType()) {
            'uuid' => $table->uuid('id')->primary(),
            'ulid' => $table->ulid('id')->primary(),
            default => $table->id(),
        };
    }

    protected static function bootTestKeys(): void
    {
        static::creating(function (self $model): void {
            if (self::keyType() !== 'int' && $model->getKey() === null) {
                $model->setAttribute('id', self::keyType() === 'uuid' ? (string) Str::uuid7() : strtolower((string) Str::ulid()));
            }
        });
    }

    public function getIncrementing(): bool
    {
        return self::keyType() === 'int';
    }

    public function getKeyType(): string
    {
        return self::keyType() === 'int' ? 'int' : 'string';
    }
}
