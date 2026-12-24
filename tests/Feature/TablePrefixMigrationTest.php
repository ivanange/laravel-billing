<?php

declare(strict_types=1);

namespace Ivanange\Billing\Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Ivanange\Billing\Models\Payment;
use Ivanange\Billing\Tests\TestCase;
use RuntimeException;

/** Builds and changes real schemas, so it runs outside the suite's shared database state. */
class TablePrefixMigrationTest extends TestCase
{
    private const TABLES = ['gateway_instances', 'calendars', 'calendar_periods', 'plans', 'plan_prices', 'subscriptions', 'coverage_periods', 'payments', 'payment_allocations'];

    private const RENAME = '2026_12_23_000001_rename_billing_tables_to_tally';

    public function refreshDatabase(): void
    {
        Schema::dropAllTables();
        // On in apps, off in Testbench's in-memory database.
        Schema::enableForeignKeyConstraints();
    }

    protected function defineDatabaseMigrations(): void {}

    /** v0.2.0 only had integer keys. */
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('billing.keys', null);
    }

    protected function tearDown(): void
    {
        Schema::dropAllTables();
        RefreshDatabaseState::$migrated = false;
        RefreshDatabaseState::$inMemoryConnections = [];

        parent::tearDown();
    }

    private function installVersion020(): void
    {
        $this->artisan('migrate', ['--path' => dirname(__DIR__).'/Fixtures/v0.2.0', '--realpath' => true])->assertSuccessful();
    }

    private function migrate(): void
    {
        $this->artisan('migrate', ['--path' => dirname(__DIR__, 2).'/database/migrations', '--realpath' => true])->assertSuccessful();
    }

    private function rollBack(int $steps): void
    {
        $this->artisan('migrate:rollback', ['--path' => dirname(__DIR__, 2).'/database/migrations', '--realpath' => true, '--step' => $steps])->assertSuccessful();
    }

    /** Two linked rows in every table, with ids that do not start at 1. */
    private function insertRows(): void
    {
        foreach ([11, 12] as $id) {
            $rows = [
                'gateway_instances' => ['name' => "Cash {$id}", 'provider' => 'offline', 'credentials' => 'encrypted', 'settings' => '{"a": 1}'],
                'calendars' => ['name' => "School {$id}"],
                'calendar_periods' => ['calendar_id' => $id, 'label' => 'Term 1', 'starts_on' => '2026-01-05', 'ends_on' => '2026-04-01'],
                'plans' => ['name' => "Plan {$id}", 'currency' => 'GHS'],
                'plan_prices' => ['plan_id' => $id, 'label' => 'Term', 'calendar_id' => $id, 'amount' => 1500],
                'subscriptions' => ['plan_id' => $id, 'billable_type' => 'member', 'billable_id' => $id, 'gateway_instance_id' => $id, 'paid_until' => '2026-04-01'],
                'coverage_periods' => ['subscription_id' => $id, 'billable_type' => 'member', 'billable_id' => $id, 'starts_on' => '2026-01-05', 'ends_on' => '2026-04-01', 'grace_ends_on' => '2026-04-01', 'amount' => 1500, 'currency' => 'GHS', 'status' => 'paid'],
                'payments' => ['gateway_instance_id' => $id, 'method' => 'cash', 'amount' => 1500, 'currency' => 'GHS', 'status' => 'confirmed', 'paid_on' => '2026-01-05', 'reference' => "R-{$id}", 'external_id' => "X-{$id}", 'notes' => 'Reçu n° 7'],
                'payment_allocations' => ['payment_id' => $id, 'coverage_period_id' => $id, 'amount' => 1500],
            ];

            foreach ($rows as $table => $row) {
                DB::table('billing_'.$table)->insert(['id' => $id, 'created_at' => '2026-01-05 10:00:00'] + $row);
            }
        }
    }

    /** @return array<string, list<array<string, mixed>>> */
    private function rows(string $prefix): array
    {
        $rows = [];
        foreach (self::TABLES as $table) {
            $rows[$table] = DB::table($prefix.$table)->orderBy('id')->get()
                // Added by a later migration than v0.2.0, and empty.
                ->map(fn (object $row): array => array_filter((array) $row, fn (string $column): bool => ! in_array($column, ['receipt_number', 'receipt_issued_at', 'receipt', 'cancelled_at', 'cancelled_by', 'cancel_reason', 'switched_from_id', 'original_ends_on', 'expected_amount', 'refund_started_at', 'refund_resolved_at', 'refund_resolved_by', 'refund_resolution'], true), ARRAY_FILTER_USE_KEY))
                ->all();
        }

        return $rows;
    }

    private function assertTables(string $present, string $absent): void
    {
        foreach (self::TABLES as $table) {
            $this->assertTrue(Schema::hasTable($present.$table), "{$present}{$table} is missing");
            $this->assertFalse(Schema::hasTable($absent.$table), "{$absent}{$table} is still there");
        }
    }

    /** @return array<string, mixed> columns, indexes and foreign keys, with their names, of the package's tables */
    private function structure(): array
    {
        $structure = [];
        foreach (self::TABLES as $table) {
            $structure[$table] = [
                'columns' => Schema::getColumnListing("tally_{$table}"),
                'indexes' => collect(Schema::getIndexes("tally_{$table}"))
                    ->reject(fn (array $index): bool => $index['primary'])
                    ->map(fn (array $index): string => $index['name'].($index['unique'] ? ' unique ' : ' ').implode(',', $index['columns']))
                    ->sort()->values()->all(),
                'links' => collect(Schema::getForeignKeys("tally_{$table}"))
                    ->map(fn (array $key): string => $key['name'].' '.implode(',', $key['columns'])." > {$key['foreign_table']} {$key['on_delete']}")
                    ->sort()->values()->all(),
            ];
        }

        return $structure;
    }

    public function test_upgrading_from_v0_2_0_keeps_every_row_and_link(): void
    {
        $this->installVersion020();
        $this->insertRows();
        $before = $this->rows('billing_');

        $this->migrate();

        $this->assertTables('tally_', absent: 'billing_');
        $this->assertSame($before, $this->rows('tally_'));
        $this->assertSame([11], Payment::query()->findOrFail(11)->coveragePeriods->modelKeys());

        // The database still refuses to orphan a payment, and still numbers new rows.
        $this->assertGreaterThan(0, DB::table('tally_calendars')->insertGetId(['name' => 'New']));
        $this->expectException(QueryException::class);
        DB::table('tally_gateway_instances')->where('id', 11)->delete();
    }

    public function test_an_upgraded_install_has_the_structure_of_a_new_one(): void
    {
        $this->migrate();
        $new = $this->structure();
        $this->assertNotEmpty($new['payments']['indexes']);
        Schema::dropAllTables();

        $this->installVersion020();
        $this->migrate();

        $this->assertSame($new, $this->structure());
    }

    public function test_the_rename_can_be_rolled_back_and_run_again(): void
    {
        $this->installVersion020();
        $this->insertRows();
        $before = $this->rows('billing_');
        $this->migrate();
        $structure = $this->structure();

        $this->rollBack(4);
        $this->assertTables('billing_', absent: 'tally_');
        $this->assertSame($before, $this->rows('billing_'));

        $this->migrate();
        $this->assertSame($before, $this->rows('tally_'));
        $this->assertSame($structure, $this->structure());
    }

    public function test_a_new_install_leaves_the_apps_own_billing_tables_alone(): void
    {
        Schema::create('billing_payments', function (Blueprint $table): void {
            $table->id();
            $table->string('app_column')->index();
        });
        DB::table('billing_payments')->insert(['id' => 5, 'app_column' => 'mine']);

        $this->migrate();

        $this->assertSame(['id', 'app_column'], Schema::getColumnListing('billing_payments'));
        $this->assertSame('mine', DB::table('billing_payments')->where('id', 5)->value('app_column'));
        $this->assertTrue(Schema::hasColumn('tally_payments', 'refund_started_at'));

        try {
            $this->artisan('migrate:rollback', ['--path' => dirname(__DIR__, 2).'/database/migrations', '--realpath' => true])->run();
            $this->fail('The rollback should have stopped.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('[billing_payments] already exists', $e->getMessage());
        }

        $this->assertSame(1, DB::table('billing_payments')->count());
    }

    public function test_an_app_that_published_the_old_migrations_ends_with_the_new_names(): void
    {
        $this->migrate();
        $new = $this->structure();
        Schema::dropAllTables();

        // The app's copies have the same file names, and the last path wins.
        $this->artisan('migrate', ['--path' => [dirname(__DIR__, 2).'/database/migrations', dirname(__DIR__).'/Fixtures/v0.2.0'], '--realpath' => true])->assertSuccessful();

        $this->assertTables('tally_', absent: 'billing_');
        $this->assertSame($new, $this->structure());
    }

    public function test_a_later_migration_finds_keys_and_indexes_by_laravels_names(): void
    {
        $this->installVersion020();
        $this->insertRows();
        $this->migrate();

        Schema::table('tally_subscriptions', function (Blueprint $table): void {
            $table->dropForeign(['plan_id']);
            $table->dropUnique(['plan_id', 'billable_type', 'billable_id']);
        });

        $this->assertSame(2, DB::table('tally_subscriptions')->count());
        $this->assertNotContains(['plan_id'], array_column(Schema::getForeignKeys('tally_subscriptions'), 'columns'));
    }

    public function test_a_new_install_can_be_rolled_back_completely(): void
    {
        $this->migrate();

        $this->rollBack(8);

        foreach (self::TABLES as $table) {
            $this->assertFalse(Schema::hasTable("tally_{$table}") || Schema::hasTable("billing_{$table}"), $table);
        }
    }

    public function test_a_name_already_taken_stops_the_upgrade_before_anything_changes(): void
    {
        $this->installVersion020();
        $this->insertRows();
        $before = $this->rows('billing_');
        Schema::create('tally_plans', fn (Blueprint $table) => $table->id());

        try {
            $this->migrate();
            $this->fail('The migration should have stopped.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('[tally_plans] already exists', $e->getMessage());
        }

        $this->assertSame($before, $this->rows('billing_'));
        $this->assertFalse(DB::table('migrations')->where('migration', self::RENAME)->exists());
    }

    public function test_an_interrupted_upgrade_finishes_when_run_again(): void
    {
        $this->installVersion020();
        $this->insertRows();
        $before = $this->rows('billing_');
        Schema::rename('billing_gateway_instances', 'tally_gateway_instances');
        Schema::rename('billing_calendars', 'tally_calendars');

        $this->migrate();

        $this->assertTables('tally_', absent: 'billing_');
        $this->assertSame($before, $this->rows('tally_'));
        $this->assertContains('tally_gateway_instances_provider_index', array_column(Schema::getIndexes('tally_gateway_instances'), 'name'));
    }
}
