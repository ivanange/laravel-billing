<?php

declare(strict_types=1);

namespace Ivanange\Billing\Database\Factories;

use Ivanange\Billing\Models\PaymentAllocation;

/** @extends BillingFactory<PaymentAllocation> */
class PaymentAllocationFactory extends BillingFactory
{
    protected const string MODEL = 'payment_allocation';

    public function definition(): array
    {
        return [
            'payment_id' => PaymentFactory::new(),
            'coverage_period_id' => CoveragePeriodFactory::new(),
            'amount' => 1500,
        ];
    }
}
