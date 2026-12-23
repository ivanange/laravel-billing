<?php

declare(strict_types=1);

namespace Ivanange\Billing\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Ivanange\Billing\Enums\SubscriptionStatus;
use Ivanange\Billing\Exceptions\BillingException;
use Ivanange\Billing\Models\Plan;
use Ivanange\Billing\Models\Subscription;
use Ivanange\Billing\Services\SubscriptionManager;
use Ivanange\Billing\Tests\TestCase;
use Throwable;

/** Two real processes with their own connection, so this needs a database server. */
class ChangePlanAtTheSameMomentTest extends TestCase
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

    public function test_two_changes_at_the_same_moment_leave_one_active_plan(): void
    {
        $this->record();
        $subscription = Subscription::query()->sole();
        $plans = [$this->plan(['name' => 'B']), $this->plan(['name' => 'C'])];
        $files = array_map(fn (): string => (string) tempnam(sys_get_temp_dir(), 'change'), $plans);

        DB::disconnect();
        $children = [];

        foreach ($plans as $i => $plan) {
            $pid = pcntl_fork();

            if ($pid === 0) {
                $this->changeInChild($subscription, $plan, $files[$i]);
            }

            $children[] = $pid;
        }

        // Hold the row until both are waiting for it, then let them go together.
        DB::transaction(function () use ($subscription): void {
            Subscription::query()->whereKey($subscription->id)->lockForUpdate()->first();
            usleep(1_500_000);
        });

        foreach ($children as $pid) {
            pcntl_waitpid($pid, $status);
        }

        $answers = array_map(fn (string $file): string => (string) file_get_contents($file), $files);
        array_map(unlink(...), $files);
        sort($answers);

        $this->assertSame(['changed', 'refused'], $answers);
        $this->assertSame(1, Subscription::query()->where('status', SubscriptionStatus::Active->value)->count());
        $this->assertSame(2, Subscription::query()->count());
    }

    private function changeInChild(Subscription $subscription, Plan $to, string $file): never
    {
        try {
            usleep(500_000);
            app(SubscriptionManager::class)->changePlan($subscription, $to);
            $answer = 'changed';
        } catch (BillingException) {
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
