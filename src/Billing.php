<?php

declare(strict_types=1);

namespace Ivanange\Billing;

use Illuminate\Database\Eloquent\Builder;
use InvalidArgumentException;
use Ivanange\Billing\Models\BillingCalendar;
use Ivanange\Billing\Models\CalendarPeriod;
use Ivanange\Billing\Models\CoveragePeriod;
use Ivanange\Billing\Models\GatewayInstance;
use Ivanange\Billing\Models\Payment;
use Ivanange\Billing\Models\PaymentAllocation;
use Ivanange\Billing\Models\Plan;
use Ivanange\Billing\Models\PlanPrice;
use Ivanange\Billing\Models\Subscription;
use Ivanange\Billing\Testing\FakeBilling;
use LogicException;

/**
 * The model classes in use: the package's own, or the app's from
 * billing.models. All code outside the models goes through here.
 */
final class Billing
{
    /** @var array<string, class-string> */
    private const array MODELS = [
        'subscription' => Subscription::class,
        'payment' => Payment::class,
        'plan' => Plan::class,
        'plan_price' => PlanPrice::class,
        'coverage_period' => CoveragePeriod::class,
        'payment_allocation' => PaymentAllocation::class,
        'gateway_instance' => GatewayInstance::class,
        'calendar' => BillingCalendar::class,
        'calendar_period' => CalendarPeriod::class,
    ];

    /**
     * An active online gateway for your tests, with no network. The returned
     * object says what happens to each charge. Refused outside "testing".
     */
    public static function fake(): FakeBilling
    {
        return FakeBilling::install();
    }

    /**
     * @param  string  $name  a key of billing.models
     * @return ($name is 'subscription' ? class-string<Subscription> : ($name is 'payment' ? class-string<Payment> : ($name is 'plan' ? class-string<Plan> : ($name is 'plan_price' ? class-string<PlanPrice> : ($name is 'coverage_period' ? class-string<CoveragePeriod> : ($name is 'payment_allocation' ? class-string<PaymentAllocation> : ($name is 'gateway_instance' ? class-string<GatewayInstance> : ($name is 'calendar' ? class-string<BillingCalendar> : ($name is 'calendar_period' ? class-string<CalendarPeriod> : never)))))))))
     */
    public static function model(string $name): string
    {
        $default = self::MODELS[$name] ?? throw new InvalidArgumentException("There is no billing model named [{$name}].");
        $class = config("billing.models.{$name}") ?? $default;

        if (! is_string($class) || ! is_a($class, $default, true)) {
            throw new LogicException("billing.models.{$name} must be a class that extends {$default}.");
        }

        return $class;
    }

    /**
     * @param  string  $name  a key of billing.models
     * @return ($name is 'subscription' ? Builder<Subscription> : ($name is 'payment' ? Builder<Payment> : ($name is 'plan' ? Builder<Plan> : ($name is 'plan_price' ? Builder<PlanPrice> : ($name is 'coverage_period' ? Builder<CoveragePeriod> : ($name is 'payment_allocation' ? Builder<PaymentAllocation> : ($name is 'gateway_instance' ? Builder<GatewayInstance> : ($name is 'calendar' ? Builder<BillingCalendar> : ($name is 'calendar_period' ? Builder<CalendarPeriod> : never)))))))))
     */
    public static function query(string $name): Builder
    {
        return self::model($name)::query();
    }
}
