<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Moves an existing install from billing_* to tally_*. A new install already
 * has the new names: nothing is renamed, and a billing_* table is the app's own.
 */
return new class extends Migration
{
    private const array TABLES = [
        'gateway_instances',
        'calendars',
        'calendar_periods',
        'plans',
        'plan_prices',
        'subscriptions',
        'coverage_periods',
        'payments',
        'payment_allocations',
    ];

    public function up(): void
    {
        $this->rename('billing_', 'tally_');
    }

    public function down(): void
    {
        $this->rename('tally_', 'billing_');
    }

    private function rename(string $from, string $to): void
    {
        $left = array_filter(self::TABLES, fn (string $table): bool => ! Schema::hasTable($to.$table));

        if ($left !== []) {
            // Check everything first: MySQL cannot undo a rename.
            foreach (array_diff(self::TABLES, $left) as $table) {
                if (Schema::hasTable($from.$table)) {
                    throw new RuntimeException("Cannot rename [{$from}{$table}]: a table named [{$to}{$table}] already exists. Nothing was renamed.");
                }
            }

            foreach ($left as $table) {
                Schema::rename($from.$table, $to.$table);
            }
        }

        // Laravel finds keys and indexes by a name built from the table's, so later migrations need
        // them to match. Also done after an interrupted run, which may have renamed only the tables.
        foreach (self::TABLES as $table) {
            $this->renameForeignKeys($to.$table, $from.$table.'_', $to.$table.'_');
            $this->renameIndexes($to.$table, $from.$table.'_', $to.$table.'_');
        }
    }

    private function renameForeignKeys(string $table, string $from, string $to): void
    {
        $connection = Schema::getConnection();
        $keys = Schema::getForeignKeys($table);
        $names = array_column($keys, 'name');

        foreach ($keys as $key) {
            // SQLite's foreign keys have no name.
            if ($key['name'] === null || ! str_contains($key['name'], $from)) {
                continue;
            }

            $name = str_replace($from, $to, $key['name']);

            if ($connection->getDriverName() === 'pgsql') {
                $grammar = $connection->getQueryGrammar();
                $connection->statement("alter table {$grammar->wrapTable($table)} rename constraint {$grammar->wrap($key['name'])} to {$grammar->wrap($name)}");

                continue;
            }

            // MySQL cannot rename a key. Add the new one before dropping the old, so the link is always enforced.
            if (! in_array($name, $names, true)) {
                Schema::table($table, fn (Blueprint $blueprint) => $blueprint
                    ->foreign($key['columns'], $name)
                    ->references($key['foreign_columns'])
                    ->on(Str::after($key['foreign_table'], $connection->getTablePrefix()))
                    ->onDelete($key['on_delete']));
            }

            Schema::table($table, fn (Blueprint $blueprint) => $blueprint->dropForeign($key['name']));
        }
    }

    private function renameIndexes(string $table, string $from, string $to): void
    {
        foreach (Schema::getIndexes($table) as $index) {
            if (! $index['primary'] && str_contains($index['name'], $from)) {
                Schema::table($table, fn (Blueprint $blueprint) => $blueprint->renameIndex($index['name'], str_replace($from, $to, $index['name'])));
            }
        }
    }
};
