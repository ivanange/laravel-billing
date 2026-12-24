<?php

declare(strict_types=1);

namespace Ivanange\Billing\Database\Factories;

use Ivanange\Billing\Enums\DurationUnit;
use Ivanange\Billing\Models\PlanPrice;

/** @extends BillingFactory<PlanPrice> */
class PlanPriceFactory extends BillingFactory
{
    protected const string MODEL = 'plan_price';

    public function definition(): array
    {
        return [
            'plan_id' => PlanFactory::new(),
            'label' => '1 month',
            'duration_unit' => DurationUnit::Month,
            'duration_count' => 1,
            'amount' => 1500,
        ];
    }
}
