<?php

declare(strict_types=1);

namespace Ivanange\Billing\Data;

/** What the app needs to start the provider's SDK. Secret: never store, cache or log it. */
final readonly class DeviceSession
{
    /** @param array<string, mixed> $clientData Passed as is to the app. */
    public function __construct(
        #[\SensitiveParameter]
        public array $clientData,
    ) {}
}
