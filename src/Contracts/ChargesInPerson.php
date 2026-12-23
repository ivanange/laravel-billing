<?php

declare(strict_types=1);

namespace Ivanange\Billing\Contracts;

use Ivanange\Billing\Data\ChargeResult;
use Ivanange\Billing\Data\DeviceRequest;
use Ivanange\Billing\Data\DeviceSession;
use Ivanange\Billing\Data\InPersonIntent;
use Ivanange\Billing\Data\StartedInPersonCharge;
use Ivanange\Billing\Models\GatewayInstance;
use Ivanange\Billing\Models\Payment;

/** A provider that takes a card in person, on a phone or a terminal. */
interface ChargesInPerson
{
    /** Gives the app what it needs to start the provider's SDK on a device. */
    public function openDevice(GatewayInstance $instance, DeviceRequest $request): DeviceSession;

    /**
     * Creates the charge the device will collect. The intent's reference is the
     * idempotency key: the same reference must never create a second charge.
     */
    public function startInPerson(GatewayInstance $instance, InPersonIntent $intent): StartedInPersonCharge;

    /** Asks the provider for the current state of the charge. The device is never trusted. */
    public function checkInPerson(GatewayInstance $instance, Payment $payment): ChargeResult;
}
