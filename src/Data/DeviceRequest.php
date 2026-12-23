<?php

declare(strict_types=1);

namespace Ivanange\Billing\Data;

/** What a device sends when it asks to take payments. */
final readonly class DeviceRequest
{
    public function __construct(
        /** The provider's id for the place where the device is used. */
        public ?string $location = null,
        /** A token made by the provider's SDK on the device. */
        #[\SensitiveParameter]
        public ?string $deviceToken = null,
    ) {}
}
