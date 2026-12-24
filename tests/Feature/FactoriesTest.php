<?php

declare(strict_types=1);

namespace Ivanange\Billing\Tests\Feature;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;
use Ivanange\Billing\Billing;
use Ivanange\Billing\Enums\PaymentStatus;
use Ivanange\Billing\Models\CoveragePeriod;
use Ivanange\Billing\Models\GatewayInstance;
use Ivanange\Billing\Models\Payment;
use Ivanange\Billing\Models\PaymentAllocation;
use Ivanange\Billing\Models\Plan;
use Ivanange\Billing\Models\Subscription;
use Ivanange\Billing\Services\SubscriptionManager;
use Ivanange\Billing\Tests\Fixtures\Models\ClubModels;
use Ivanange\Billing\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class FactoriesTest extends TestCase
{
    public function test_a_subscription_paid_until_a_date(): void
    {
        $member = $this->member();
        $plan = Plan::factory()->create(['grace_days' => 3, 'currency' => 'EUR']);

        $subscription = Subscription::factory()->for($plan, 'plan')->for($member, 'billable')->paidUntil('2026-04-30', 2000)->create()->refresh();

        $this->assertSame('2026-04-30', $subscription->paid_until?->toDateString());
        $this->assertTrue($member->isCovered(CarbonImmutable::parse('2026-05-03')));
        $this->assertFalse($member->isCovered(CarbonImmutable::parse('2026-05-04')));

        $period = CoveragePeriod::query()->sole();
        $payment = Payment::query()->sole();
        $this->assertSame([2000, 2000, 2000], [$period->amount, $payment->amount, PaymentAllocation::query()->sole()->amount]);
        $this->assertSame([PaymentStatus::Confirmed, 'EUR', 'RCT-2026-000001', 'Ama'], [$payment->status, $payment->currency, $payment->receipt_number, $payment->receipt['payer']]);

        // The rows are good enough for the real services.
        app(SubscriptionManager::class)->cancelNow($subscription);
        $this->assertFalse($member->isCovered(CarbonImmutable::parse('2026-04-01')));
    }

    /** @return array<string, array{string, bool}> */
    public static function dates(): array
    {
        return ['long past' => ['2025-11-30', false], 'today' => ['2026-03-10', true], 'far ahead' => ['2027-03-09', true]];
    }

    #[DataProvider('dates')]
    public function test_the_customer_is_covered_today_only_when_the_date_says_so(string $date, bool $covered): void
    {
        Subscription::factory()->for($member = $this->member(), 'billable')->paidUntil($date)->create();

        $this->assertSame($covered, $member->isCovered());
    }

    public function test_every_model_has_one_and_builds_the_apps_own_class(): void
    {
        foreach ([config('billing.models', []), ClubModels::ALL] as $models) {
            config(['billing.models' => $models]);

            foreach (array_keys(ClubModels::ALL) as $name) {
                $class = Billing::model($name);
                $factory = $class::factory();
                $this->assertInstanceOf(Factory::class, $factory);

                if ($name === 'subscription') {
                    $factory = $factory->for($this->member(), 'billable');
                }

                if (in_array($name, ['coverage_period', 'payment_allocation'], true)) {
                    $subscription = Billing::model('subscription')::factory()->for($this->member(), 'billable')->create();
                    $period = Billing::model('coverage_period')::factory()->create(['subscription_id' => $subscription->id]);
                    $factory = $factory->state($name === 'coverage_period' ? ['subscription_id' => $subscription->id] : ['coverage_period_id' => $period->id]);
                }

                $this->assertSame($class, $factory->create()::class);
            }
        }
    }

    public function test_a_confirmed_payment_has_a_receipt_and_an_active_gateway_is_alone(): void
    {
        $this->assertSame('RCT-2026-000001', Payment::factory()->confirmed()->create()->receipt_number);

        GatewayInstance::factory()->active()->count(2)->create();
        $this->assertSame(1, GatewayInstance::query()->active()->count());
    }
}
