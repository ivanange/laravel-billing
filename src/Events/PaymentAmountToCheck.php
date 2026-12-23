<?php

declare(strict_types=1);

namespace Ivanange\Billing\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Ivanange\Billing\Models\Payment;

/**
 * The provider says this payment was paid, but with another amount or
 * currency, or an amount we cannot read. It gives no cover until staff
 * accept it. Replaces PaymentFailed for this case.
 */
final class PaymentAmountToCheck
{
    use Dispatchable;

    public function __construct(public readonly Payment $payment) {}
}
