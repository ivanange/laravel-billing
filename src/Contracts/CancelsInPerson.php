<?php

declare(strict_types=1);

namespace Ivanange\Billing\Contracts;

use Ivanange\Billing\Data\ChargeResult;
use Ivanange\Billing\Models\GatewayInstance;
use Ivanange\Billing\Models\Payment;

/** An in-person provider whose charges can be cancelled from the server. */
interface CancelsInPerson
{
    /**
     * Returns the state after the attempt: failed when the charge is cancelled,
     * succeeded when the card was already charged.
     */
    public function cancelInPerson(GatewayInstance $instance, Payment $payment): ChargeResult;
}
