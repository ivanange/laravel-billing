<?php

declare(strict_types=1);

namespace Ivanange\Billing\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Ivanange\Billing\Models\Subscription;

/** Resumed by staff, or by a payment made after the cancellation. */
final class SubscriptionResumed
{
    use Dispatchable;

    public function __construct(public readonly Subscription $subscription) {}
}
