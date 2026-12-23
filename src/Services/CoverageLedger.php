<?php

declare(strict_types=1);

namespace Ivanange\Billing\Services;

use Carbon\CarbonImmutable;
use Ivanange\Billing\Billing;
use Ivanange\Billing\Enums\PeriodStatus;
use Ivanange\Billing\Models\Plan;
use Ivanange\Billing\Models\Subscription;

/**
 * The one place derived coverage values are recomputed.
 */
class CoverageLedger
{
    public function refresh(Subscription $subscription): Subscription
    {
        // Locking read: a plain one could miss periods another request just committed.
        $last = Billing::query('coverage_period')
            ->where('subscription_id', $subscription->getKey())
            ->where('status', PeriodStatus::Paid->value)
            ->orderByDesc('ends_on')
            ->lockForUpdate()
            ->first();

        $subscription->forceFill(['paid_until' => $last?->ends_on])->save();

        return $subscription;
    }

    public function graceEnd(Plan $plan, CarbonImmutable $endsOn): CarbonImmutable
    {
        return $endsOn->addDays(max(0, (int) $plan->grace_days));
    }

    public function applyGrace(Plan $plan): void
    {
        Billing::query('coverage_period')
            ->whereIn('subscription_id', Billing::query('subscription')->select('id')->where('plan_id', $plan->getKey()))
            // Cover ended by "cancel now" stays ended.
            ->whereNull('original_ends_on')
            ->chunkById(500, function ($periods) use ($plan): void {
                foreach ($periods as $period) {
                    $period->forceFill(['grace_ends_on' => $this->graceEnd($plan, $period->ends_on)])->save();
                }
            });
    }
}
