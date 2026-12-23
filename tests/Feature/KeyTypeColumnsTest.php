<?php

declare(strict_types=1);

namespace Ivanange\Billing\Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\Schema;
use Ivanange\Billing\Tests\TestCase;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;

/** Installs the tables with each setting and reads the column types back. */
class KeyTypeColumnsTest extends TestCase
{
    private const array USERS = ['recorded_by', 'confirmed_by', 'voided_by', 'refunded_by', 'refund_resolved_by'];

    private const array APP_KEYS = [
        'tally_subscriptions' => ['billable_id', 'payer_id'],
        'tally_coverage_periods' => ['billable_id'],
        'tally_payments' => ['payer_id'],
    ];

    public function refreshDatabase(): void
    {
        Schema::dropAllTables();
    }

    protected function defineDatabaseMigrations(): void {}

    protected function tearDown(): void
    {
        Builder::defaultMorphKeyType('int');
        Schema::dropAllTables();
        RefreshDatabaseState::$migrated = false;
        RefreshDatabaseState::$inMemoryConnections = [];

        parent::tearDown();
    }

    private function install(mixed $keys): void
    {
        config(['billing.keys' => $keys]);
        $this->artisan('migrate', ['--path' => dirname(__DIR__, 2).'/database/migrations', '--realpath' => true])->assertSuccessful();
    }

    /** The type this database gives a column of that kind. */
    private function typeOf(string $kind): string
    {
        Schema::dropIfExists('probe');
        Schema::create('probe', function (Blueprint $table) use ($kind): void {
            match ($kind) {
                'uuid' => $table->uuid('x'),
                'ulid' => $table->ulid('x'),
                default => $table->unsignedBigInteger('x'),
            };
        });

        return Schema::getColumnType('probe', 'x', true);
    }

    private function assertTypes(string $user, string $app): void
    {
        foreach (self::USERS as $column) {
            $this->assertSame($this->typeOf($user), Schema::getColumnType('tally_payments', $column, true), $column);
        }

        foreach (self::APP_KEYS as $table => $columns) {
            foreach ($columns as $column) {
                $this->assertSame($this->typeOf($app), Schema::getColumnType($table, $column, true), "{$table}.{$column}");
            }
        }
    }

    #[DataProvider('settings')]
    public function test_each_setting_gives_its_column_types(mixed $keys, string $user, string $app): void
    {
        $this->install($keys);

        $this->assertTypes($user, $app);
    }

    /** @return iterable<string, array{mixed, string, string}> */
    public static function settings(): iterable
    {
        yield 'nothing configured' => [null, 'int', 'int'];
        yield 'config published before the setting existed' => [[], 'int', 'int'];
        yield 'integers' => [['user' => 'int', 'billable' => 'int'], 'int', 'int'];
        yield 'uuid' => [['user' => 'uuid', 'billable' => 'uuid'], 'uuid', 'uuid'];
        yield 'ulid' => [['user' => 'ulid', 'billable' => 'ulid'], 'ulid', 'ulid'];
        yield 'mixed' => [['user' => 'int', 'billable' => 'uuid'], 'int', 'uuid'];
    }

    public function test_the_default_follows_laravels_own_setting_and_int_overrides_it(): void
    {
        Schema::morphUsingUuids();
        $this->install(null);
        $this->assertTypes('int', 'uuid');

        Schema::dropAllTables();
        $this->install(['billable' => 'int']);
        $this->assertTypes('int', 'int');
    }

    public function test_an_unknown_type_stops_the_migration_by_config_key(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('billing.keys.billable');

        $this->install(['billable' => 'guid']);
    }
}
