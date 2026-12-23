<?php

declare(strict_types=1);

namespace Ivanange\Billing\Data;

use InvalidArgumentException;

/** One in-person charge to create. The amount is in minor units. */
final readonly class InPersonIntent
{
    /** @param array<string, scalar|null> $metadata */
    public function __construct(
        public string $reference,
        public int $amount,
        public string $currency,
        public string $method,
        /** The app's installation id, for providers that send the charge to one device. */
        public ?string $deviceId = null,
        public ?string $description = null,
        public array $metadata = [],
    ) {
        if ($amount <= 0) {
            throw new InvalidArgumentException('An in-person charge needs a positive amount.');
        }

        if (strlen($currency) !== 3) {
            throw new InvalidArgumentException('Currency must be a 3-letter ISO code.');
        }
    }
}
