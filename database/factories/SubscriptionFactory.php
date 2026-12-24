<?php

declare(strict_types=1);

namespace Ivanange\Billing\Database\Factories;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Ivanange\Billing\Enums\PaymentStatus;
use Ivanange\Billing\Enums\PeriodStatus;
use Ivanange\Billing\Enums\SubscriptionStatus;
use Ivanange\Billing\Models\Subscription;
use Ivanange\Billing\Receipts\ReceiptIssuer;
use Ivanange\Billing\Services\CoverageLedger;

/** @extends BillingFactory<Subscription> */
class SubscriptionFactory extends BillingFactory
{
    protected const string MODEL = 'subscription';

    public function definition(): array
    {
        return [
            'plan_id' => PlanFactory::new(),
            'status' => SubscriptionStatus::Active,
        ];
    }

    /**
     * Paid up to and including this day, with the confirmed payment, its
     * allocation, its period and its receipt. The cover is one month long, or
     * longer when needed to include today.
     */
    public function paidUntil(DateTimeInterface|string $date, int $amount = 1500): static
    {
        $endsOn = CarbonImmutable::parse($date)->startOfDay();
        $startsOn = $endsOn->subMonthNoOverflow()->addDay()->min(CarbonImmutable::today());

        return $this->afterCreating(function (Subscription $subscription) use ($startsOn, $endsOn, $amount): void {
            $subscription->getConnection()->transaction(function () use ($subscription, $startsOn, $endsOn, $amount): void {
                $customer = ['type' => $subscription->getAttribute('billable_type'), 'id' => $subscription->getAttribute('billable_id')];

                $payment = PaymentFactory::new()->create([
                    'payer_type' => $customer['type'],
                    'payer_id' => $customer['id'],
                    'amount' => $amount,
                    'currency' => $subscription->plan->currency,
                    'paid_on' => $startsOn,
                    'status' => PaymentStatus::Confirmed,
                    'confirmed_at' => $startsOn,
                ]);
                $period = CoveragePeriodFactory::new()->create([
                    'subscription_id' => $subscription->getKey(),
                    'starts_on' => $startsOn,
                    'ends_on' => $endsOn,
                    'amount' => $amount,
                    'status' => PeriodStatus::Paid,
                ]);
                PaymentAllocationFactory::new()->create([
                    'payment_id' => $payment->getKey(),
                    'coverage_period_id' => $period->getKey(),
                    'amount' => $amount,
                ]);

                app(CoverageLedger::class)->refresh($subscription);
                app(ReceiptIssuer::class)->issue($payment);
            });
        });
    }
}
