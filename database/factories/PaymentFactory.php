<?php

declare(strict_types=1);

namespace Ivanange\Billing\Database\Factories;

use Carbon\CarbonImmutable;
use Ivanange\Billing\Enums\PaymentStatus;
use Ivanange\Billing\Gateways\Providers\OfflineProvider;
use Ivanange\Billing\Models\Payment;
use Ivanange\Billing\Receipts\ReceiptIssuer;

/** @extends BillingFactory<Payment> */
class PaymentFactory extends BillingFactory
{
    protected const string MODEL = 'payment';

    public function definition(): array
    {
        return [
            'gateway_instance_id' => GatewayInstanceFactory::new(),
            'method' => OfflineProvider::CASH,
            'amount' => 1500,
            'currency' => 'GHS',
            'status' => PaymentStatus::Recorded,
            'paid_on' => CarbonImmutable::today(),
        ];
    }

    /** Money received, with its receipt. It covers nobody: use Subscription::factory()->paidUntil() for that. */
    public function confirmed(): static
    {
        return $this
            ->state(['status' => PaymentStatus::Confirmed, 'confirmed_at' => CarbonImmutable::now()])
            ->afterCreating(function (Payment $payment): void {
                $payment->getConnection()->transaction(fn () => app(ReceiptIssuer::class)->issue($payment));
            });
    }
}
