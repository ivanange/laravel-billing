<?php

declare(strict_types=1);

namespace Ivanange\Billing\Database\Factories;

use Ivanange\Billing\Models\BillingCalendar;

/** @extends BillingFactory<BillingCalendar> */
class BillingCalendarFactory extends BillingFactory
{
    protected const string MODEL = 'calendar';

    public function definition(): array
    {
        return [
            'name' => 'School year',
        ];
    }
}
