<?php

declare(strict_types=1);

namespace Ivanange\Billing\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Ivanange\Billing\Models\Payment;
use Ivanange\Billing\Services\PaymentConfirmer;
use Ivanange\Billing\Tests\Fixtures\User;
use Ivanange\Billing\Tests\TestCase;
use Throwable;

/** Two real processes with their own connection, so this needs a database server. */
class ReceiptAtTheSameMomentTest extends TestCase
{
    /** @var list<string> nothing is wrapped in a transaction: the other processes must see the rows */
    protected array $connectionsToTransact = [];

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::connection()->getDriverName() === 'sqlite' || ! function_exists('pcntl_fork') || ! function_exists('posix_kill')) {
            $this->markTestSkipped('Needs a database server, pcntl and posix.');
        }
    }

    protected function tearDown(): void
    {
        // The rows were really committed: the next test migrates from scratch.
        RefreshDatabaseState::$migrated = false;

        parent::tearDown();
    }

    public function test_the_first_two_receipts_of_a_year_get_two_numbers_in_a_row(): void
    {
        config(['billing.confirmation.second_person' => true, 'billing.gateways.one_active_per_provider' => false]);
        $payments = [$this->record(), $this->record()];
        $by = $this->user();
        $files = array_map(fn (): string => (string) tempnam(sys_get_temp_dir(), 'receipt'), $payments);

        DB::disconnect();
        $children = [];
        // Both wait for the same moment, then confirm together.
        $at = microtime(true) + 1.5;

        foreach ($payments as $i => $payment) {
            $pid = pcntl_fork();

            if ($pid === 0) {
                $this->confirmInChild($payment, $by, $at, $files[$i]);
            }

            $children[] = $pid;
        }

        foreach ($children as $pid) {
            pcntl_waitpid($pid, $status);
        }

        $answers = array_map(fn (string $file): string => (string) file_get_contents($file), $files);
        array_map(unlink(...), $files);
        sort($answers);

        $this->assertSame(['RCT-2026-000001', 'RCT-2026-000002'], $answers);
    }

    private function confirmInChild(Payment $payment, User $by, float $at, string $file): never
    {
        try {
            DB::beginTransaction();
            time_sleep_until($at);
            app(PaymentConfirmer::class)->confirm($payment, $by);
            // Hold the series, so the other one has to wait for it.
            usleep(300_000);
            DB::commit();
            $answer = (string) $payment->refresh()->receipt_number;
        } catch (Throwable $e) {
            $answer = $e::class.': '.$e->getMessage();
        }

        file_put_contents($file, $answer);

        // Not exit(): PHPUnit's and the test suite's shutdown code belongs to the parent.
        posix_kill(getmypid(), SIGKILL);
        exit;
    }
}
