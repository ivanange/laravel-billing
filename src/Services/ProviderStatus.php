<?php

declare(strict_types=1);

namespace Ivanange\Billing\Services;

use Ivanange\Billing\Contracts\ChargesInPerson;
use Ivanange\Billing\Contracts\ChargesOnce;
use Ivanange\Billing\Data\ChargeResult;
use Ivanange\Billing\Models\Payment;

/** Asks a payment's provider what became of it. */
class ProviderStatus
{
    /** The provider's answer, or null when its driver cannot be asked. Provider errors are thrown. */
    public function ask(Payment $payment): ?ChargeResult
    {
        $instance = $payment->gatewayInstance;
        $provider = $instance->gateway();

        return match (true) {
            $payment->isInPerson() => $provider instanceof ChargesInPerson ? $provider->checkInPerson($instance, $payment) : null,
            $provider instanceof ChargesOnce => $provider->verify($instance, (string) $payment->reference),
            default => null,
        };
    }
}
