<?php

declare(strict_types=1);

namespace Ivanange\Billing\Tests\Fixtures\Models;

/** An app that replaces all nine models. The prefix changes every key Laravel would guess. */
final class ClubModels
{
    /** @var array<string, class-string> */
    public const array ALL = [
        'subscription' => ClubSubscription::class,
        'payment' => ClubPayment::class,
        'plan' => ClubPlan::class,
        'plan_price' => ClubPlanPrice::class,
        'coverage_period' => ClubCoveragePeriod::class,
        'payment_allocation' => ClubPaymentAllocation::class,
        'gateway_instance' => ClubGatewayInstance::class,
        'calendar' => ClubBillingCalendar::class,
        'calendar_period' => ClubCalendarPeriod::class,
    ];
}
