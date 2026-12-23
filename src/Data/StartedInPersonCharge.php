<?php

declare(strict_types=1);

namespace Ivanange\Billing\Data;

/** A charge waiting for a card on the device. */
final readonly class StartedInPersonCharge
{
    /** @param array<string, mixed> $clientData Passed as is to the app. Secret: never store or log it. */
    public function __construct(
        public string $reference,
        #[\SensitiveParameter]
        public array $clientData,
        public ?string $externalId = null,
    ) {}
}
