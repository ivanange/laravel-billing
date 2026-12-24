<?php

declare(strict_types=1);

namespace Ivanange\Billing\Database\Factories;

use Carbon\CarbonImmutable;
use Ivanange\Billing\Billing;
use Ivanange\Billing\Enums\PeriodStatus;
use Ivanange\Billing\Models\CoveragePeriod;
use Ivanange\Billing\Models\Subscription;

/** @extends BillingFactory<CoveragePeriod> */
class CoveragePeriodFactory extends BillingFactory
{
    protected const string MODEL = 'coverage_period';

    public function definition(): array
    {
        return [
            'subscription_id' => SubscriptionFactory::new(),
            // The same customer as the subscription.
            'billable_type' => fn (array $attributes) => $this->subscription($attributes)->getAttribute('billable_type'),
            'billable_id' => fn (array $attributes) => $this->subscription($attributes)->getAttribute('billable_id'),
            'starts_on' => CarbonImmutable::today(),
            'ends_on' => CarbonImmutable::today()->addMonthNoOverflow()->subDay(),
            'grace_ends_on' => fn (array $attributes) => CarbonImmutable::parse($attributes['ends_on'])->addDays($this->subscription($attributes)->plan->grace_days),
            'label' => '1 month',
            'amount' => 1500,
            'currency' => fn (array $attributes) => $this->subscription($attributes)->plan->currency,
            // Waiting for its payment. Use Subscription::factory()->paidUntil() for paid cover.
            'status' => PeriodStatus::Pending,
        ];
    }

    /** @param  array<string, mixed>  $attributes */
    private function subscription(array $attributes): Subscription
    {
        return Billing::query('subscription')->findOrFail($attributes['subscription_id']);
    }
}
