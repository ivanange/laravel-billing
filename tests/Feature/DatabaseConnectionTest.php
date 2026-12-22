<?php

declare(strict_types=1);

namespace Ivanange\Billing\Tests\Feature;

use Illuminate\Support\Facades\DB;
use Ivanange\Billing\Tests\TestCase;
use PDO;

class DatabaseConnectionTest extends TestCase
{
    /**
     * CI sets EXPECTED_DB_DRIVER next to DB_CONNECTION, so a job whose DB_*
     * variables get lost fails here instead of passing on SQLite.
     */
    public function test_the_suite_runs_on_the_requested_database(): void
    {
        $requested = (string) env('EXPECTED_DB_DRIVER', env('DB_CONNECTION'));

        $expected = match ($requested) {
            'testing' => 'sqlite',
            'mariadb' => 'mysql', // MariaDB uses PDO's mysql driver.
            default => $requested,
        };

        $this->assertSame($expected, DB::connection()->getPdo()->getAttribute(PDO::ATTR_DRIVER_NAME));
    }
}
