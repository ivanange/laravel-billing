<?php

declare(strict_types=1);

namespace Ivanange\Billing\Tests\Feature\Online;

use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Ivanange\Billing\Data\ChargeResult;
use Ivanange\Billing\Enums\ChargeStatus;
use Ivanange\Billing\Enums\PaymentStatus;
use Ivanange\Billing\Exceptions\InvalidPaymentTransition;
use Ivanange\Billing\Models\CoveragePeriod;
use Ivanange\Billing\Models\Payment;
use Ivanange\Billing\Services\AmountChecker;
use Ivanange\Billing\Services\OnlinePaymentSettler;
use Ivanange\Billing\Tests\Fixtures\User;
use Ivanange\Billing\Tests\Support\OnlineHelpers;
use Ivanange\Billing\Tests\TestCase;
use Throwable;

/** Two real processes with their own connection, so this needs a database server. */
class AcceptAtTheSameMomentTest extends TestCase
{
    use OnlineHelpers;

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

    public function test_two_people_accepting_at_the_same_moment_give_one_cover(): void
    {
        $payment = $this->startCheckout();
        app(OnlinePaymentSettler::class)->settle($payment, new ChargeResult(ChargeStatus::Succeeded, (string) $payment->reference, 1400, 'GHS', 'x'));
        $people = [$this->user('Kofi'), $this->user('Abena')];
        $files = array_map(fn (): string => (string) tempnam(sys_get_temp_dir(), 'accept'), $people);

        DB::disconnect();
        $children = [];

        foreach ($people as $i => $person) {
            $pid = pcntl_fork();

            if ($pid === 0) {
                $this->acceptInChild($payment, $person, $files[$i]);
            }

            $children[] = $pid;
        }

        // Hold the row until both are waiting for it, then let them go together.
        DB::transaction(function () use ($payment): void {
            Payment::query()->whereKey($payment->id)->lockForUpdate()->first();
            usleep(1_500_000);
        });

        foreach ($children as $pid) {
            pcntl_waitpid($pid, $status);
        }

        $answers = array_map(fn (string $file): string => (string) file_get_contents($file), $files);
        array_map(unlink(...), $files);
        sort($answers);

        $this->assertSame(['accepted', 'refused'], $answers);
        $this->assertSame(1, CoveragePeriod::query()->count());
        $payment->refresh();
        $this->assertSame([PaymentStatus::Confirmed, 1400, 1500], [$payment->status, $payment->amount, $payment->expected_amount]);
    }

    private function acceptInChild(Payment $payment, User $person, string $file): never
    {
        try {
            usleep(500_000);
            app(AmountChecker::class)->accept($payment, $person);
            $answer = 'accepted';
        } catch (InvalidPaymentTransition) {
            $answer = 'refused';
        } catch (Throwable $e) {
            $answer = $e::class.': '.$e->getMessage();
        }

        file_put_contents($file, $answer);

        // Not exit(): PHPUnit's and the test suite's shutdown code belongs to the parent.
        posix_kill(getmypid(), SIGKILL);
        exit;
    }
}
