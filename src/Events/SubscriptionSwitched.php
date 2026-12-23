<?php

declare(strict_types=1);

namespace Ivanange\Billing\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Ivanange\Billing\Models\Subscription;

/** The customer changed plan. */
final class SubscriptionSwitched
{
    use Dispatchable;

    public function __construct(
        public readonly Subscription $from,
        public readonly Subscription $to,
        /** Minor units paid for days that were cut, when the change was immediate; null otherwise. The package credits nothing itself. */
        public readonly ?int $unusedAmount,
    ) {}
}
