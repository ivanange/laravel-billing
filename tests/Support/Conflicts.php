<?php

declare(strict_types=1);

namespace Ivanange\Billing\Tests\Support;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Makes the database refuse a transaction, as it does when two of them meet. */
trait Conflicts
{
    /** @var list<string> a retry only happens when no transaction is already open, so tests really commit */
    protected array $connectionsToTransact = [];

    protected function tearDown(): void
    {
        // The rows were really committed: the next test migrates from scratch.
        RefreshDatabaseState::$migrated = false;

        parent::tearDown();
    }

    /**
     * The next $times queries that write to the table fail with $message.
     *
     * @return object{left: int, seen: int}
     */
    private function conflictOn(string $table, int $times, string $message = 'Record has changed since last read in table; try restarting transaction', string $verb = '(insert|update)'): object
    {
        $state = (object) ['left' => $times, 'seen' => 0];

        DB::listen(function (QueryExecuted $query) use ($table, $message, $verb, $state): void {
            if ($state->left > 0 && preg_match("/^{$verb}\\b.*\\b{$table}\\b/is", $query->sql) === 1) {
                $state->left--;
                $state->seen++;

                throw new RuntimeException($message);
            }
        });

        return $state;
    }
}
