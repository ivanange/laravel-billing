<?php

declare(strict_types=1);

namespace Ivanange\Billing\Tests\Fixtures;

use Ivanange\Billing\Contracts\ChargesInPerson;
use Ivanange\Billing\Contracts\PaymentProvider;
use Ivanange\Billing\Data\ChargeResult;
use Ivanange\Billing\Data\DeviceRequest;
use Ivanange\Billing\Data\DeviceSession;
use Ivanange\Billing\Data\InPersonIntent;
use Ivanange\Billing\Data\StartedInPersonCharge;
use Ivanange\Billing\Models\GatewayInstance;
use Ivanange\Billing\Models\Payment;
use Ivanange\Billing\Testing\FakeInPersonProvider;
use Ivanange\Billing\Testing\FakeTerminal;

/** Takes a card in person but cannot cancel a charge. */
final readonly class NoCancelProvider implements ChargesInPerson, PaymentProvider
{
    public function __construct(private FakeTerminal $terminal) {}

    public static function key(): string
    {
        return 'no_cancel';
    }

    public static function label(): string
    {
        return 'No cancel';
    }

    public static function credentialFields(): array
    {
        return [];
    }

    public static function settingFields(): array
    {
        return [];
    }

    public static function methods(): array
    {
        return FakeInPersonProvider::methods();
    }

    public function openDevice(GatewayInstance $instance, DeviceRequest $request): DeviceSession
    {
        return new DeviceSession([]);
    }

    public function startInPerson(GatewayInstance $instance, InPersonIntent $intent): StartedInPersonCharge
    {
        return $this->terminal->start($intent);
    }

    public function checkInPerson(GatewayInstance $instance, Payment $payment): ChargeResult
    {
        return $this->terminal->result($payment);
    }
}
