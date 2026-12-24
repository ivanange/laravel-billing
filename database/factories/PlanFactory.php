<?php

declare(strict_types=1);

namespace Ivanange\Billing\Database\Factories;

use Ivanange\Billing\Models\Plan;

/** @extends BillingFactory<Plan> */
class PlanFactory extends BillingFactory
{
    protected const string MODEL = 'plan';

    public function definition(): array
    {
        return [
            'name' => 'Monthly plan',
            'currency' => 'GHS',
            'grace_days' => 0,
            'is_active' => true,
        ];
    }
}
