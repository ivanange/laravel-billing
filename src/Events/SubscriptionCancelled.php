<?php

declare(strict_types=1);

namespace Ivanange\Billing\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Ivanange\Billing\Models\Subscription;

/** Not fired for a plan change: see SubscriptionSwitched. */
final class SubscriptionCancelled
{
    use Dispatchable;

    public function __construct(
        public readonly Subscription $subscription,
        /** True for "cancel now": cover ended today instead of running to its end. */
        public readonly bool $coverEnded,
    ) {}
}
