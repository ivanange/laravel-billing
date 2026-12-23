<?php

declare(strict_types=1);

namespace Ivanange\Billing\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;
use Ivanange\Billing\Models\GatewayInstance;

/**
 * A provider's webhook was accepted, including events the package ignores.
 * Any payment it concerns is already settled.
 *
 * The payload is the provider's own and can hold phone numbers and emails.
 * When $signed is false, anyone may have sent it: do not act on it.
 */
final class WebhookReceived
{
    use Dispatchable, SerializesModels;

    /** @param array<array-key, mixed> $payload */
    public function __construct(
        public readonly GatewayInstance $instance,
        public readonly array $payload,
        public readonly bool $signed,
    ) {}
}
