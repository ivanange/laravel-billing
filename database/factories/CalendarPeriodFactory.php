<?php

declare(strict_types=1);

namespace Ivanange\Billing\Database\Factories;

use Carbon\CarbonImmutable;
use Ivanange\Billing\Models\CalendarPeriod;

/** @extends BillingFactory<CalendarPeriod> */
class CalendarPeriodFactory extends BillingFactory
{
    protected const string MODEL = 'calendar_period';

    public function definition(): array
    {
        return [
            'calendar_id' => BillingCalendarFactory::new(),
            'label' => 'Term 1',
            'starts_on' => CarbonImmutable::today()->startOfMonth(),
            'ends_on' => CarbonImmutable::today()->startOfMonth()->addMonths(3)->subDay(),
        ];
    }
}
