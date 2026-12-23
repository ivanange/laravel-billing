<?php

declare(strict_types=1);

namespace Ivanange\Billing\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;
use Ivanange\Billing\Data\ChargeResult;
use Ivanange\Billing\Models\GatewayInstance;
use Ivanange\Billing\Models\Payment;

/**
 * A webhook was applied to this payment. It also fires for a repeated
 * webhook that changed nothing: use PaymentConfirmed to act once.
 */
final class WebhookHandled
{
    use Dispatchable, SerializesModels;

    public function __construct(
        public readonly GatewayInstance $instance,
        public readonly Payment $payment,
        public readonly ChargeResult $result,
    ) {}
}
