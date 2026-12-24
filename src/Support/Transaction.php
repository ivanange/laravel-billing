<?php

declare(strict_types=1);

namespace Ivanange\Billing\Support;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DetectsConcurrencyErrors;
use Throwable;

/**
 * A transaction that starts again when the database refuses it because of
 * another one at the same moment: a deadlock, or MariaDB's "Record has
 * changed since last read" (innodb_snapshot_isolation, on by default since
 * 11.6.2).
 *
 * The work may run several times, so it must not call a provider, send
 * anything or change an object of the caller before its last line. Events
 * and logs go through afterCommit().
 *
 * Laravel's own $attempts is not used: it also starts again after a lock
 * timeout (50 seconds each by default), and does not pause between tries.
 */
final class Transaction
{
    use DetectsConcurrencyErrors;

    /**
     * Each round at least one of the transactions in conflict succeeds, so
     * this many at the same moment always get through.
     */
    public const TRIES = 10;

    /** No new try after this, so a web request or a webhook does not hang. */
    public const STOP_AFTER_SECONDS = 10;

    /**
     * Inside a caller's transaction there is one try: the database has
     * undone the caller's work too, so only the caller can start again.
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    public static function run(ConnectionInterface $db, Closure $work): mixed
    {
        if ($db->transactionLevel() > 0) {
            return $db->transaction($work);
        }

        $startedAt = hrtime(true);

        for ($try = 1; ; $try++) {
            $committed = false;

            try {
                return $db->transaction(function () use ($db, $work, &$committed): mixed {
                    // First in line, so it is known before any listener runs.
                    if ($db instanceof Connection) {
                        $db->afterCommit(function () use (&$committed): void {
                            $committed = true;
                        });
                    }

                    return $work();
                });
            } catch (Throwable $e) {
                $elapsed = (hrtime(true) - $startedAt) / 1e9;

                // After the commit, the error comes from a listener: the work is done.
                if ($committed || $try >= self::TRIES || $elapsed >= self::STOP_AFTER_SECONDS || ! (new self)->isConflict($e)) {
                    throw $e;
                }

                // A random pause, so the same ones do not meet again.
                usleep(random_int(5_000, 20_000 * $try));
            }
        }
    }

    private function isConflict(Throwable $e): bool
    {
        return $this->causedByConcurrencyError($e) && ! str_contains($e->getMessage(), 'Lock wait timeout exceeded');
    }
}
