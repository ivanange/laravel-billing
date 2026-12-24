<?php

declare(strict_types=1);

namespace Ivanange\Billing\Testing;

use Ivanange\Billing\Contracts\CancelsInPerson;
use Ivanange\Billing\Contracts\ChargesInPerson;
use Ivanange\Billing\Contracts\PaymentProvider;
use Ivanange\Billing\Contracts\Refunds;
use Ivanange\Billing\Contracts\SignsWebhooks;
use Ivanange\Billing\Contracts\TestOnly;
use Ivanange\Billing\Data\ChargeResult;
use Ivanange\Billing\Data\DeviceRequest;
use Ivanange\Billing\Data\DeviceSession;
use Ivanange\Billing\Data\InPersonIntent;
use Ivanange\Billing\Data\StartedInPersonCharge;
use Ivanange\Billing\Gateways\PaymentMethod;
use Ivanange\Billing\Gateways\SettingField;
use Ivanange\Billing\Models\GatewayInstance;
use Ivanange\Billing\Models\Payment;
use Ivanange\Billing\Testing\Concerns\SignsFakeWebhooks;

/**
 * An in-person provider for tests. Register it with FakeTerminal::install(),
 * which also returns the terminal that decides what happens to each charge.
 */
final readonly class FakeInPersonProvider implements CancelsInPerson, ChargesInPerson, PaymentProvider, Refunds, SignsWebhooks, TestOnly
{
    use SignsFakeWebhooks;

    public const string CARD_PRESENT = 'card_present';

    public function __construct(private FakeTerminal $terminal) {}

    public static function key(): string
    {
        return 'fake_in_person';
    }

    public static function label(): string
    {
        return 'Fake terminal';
    }

    public static function credentialFields(): array
    {
        return [new SettingField('webhook_secret', SettingField::SECRET, 'Webhook secret', required: true)];
    }

    public static function settingFields(): array
    {
        return [];
    }

    public static function methods(): array
    {
        return [new PaymentMethod(self::CARD_PRESENT, 'Card present')];
    }

    public function openDevice(GatewayInstance $instance, DeviceRequest $request): DeviceSession
    {
        return new DeviceSession(['connection_token' => 'fake_connection_token']);
    }

    public function startInPerson(GatewayInstance $instance, InPersonIntent $intent): StartedInPersonCharge
    {
        return $this->terminal->start($intent);
    }

    public function checkInPerson(GatewayInstance $instance, Payment $payment): ChargeResult
    {
        $this->terminal->answer();

        return $this->terminal->result($payment);
    }

    public function cancelInPerson(GatewayInstance $instance, Payment $payment): ChargeResult
    {
        $this->terminal->answer();

        return $this->terminal->cancel($payment);
    }

    public function refund(GatewayInstance $instance, Payment $payment, ?int $amount = null): ChargeResult
    {
        return $this->terminal->refund($payment, $amount);
    }
}
