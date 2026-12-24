<?php

declare(strict_types=1);

namespace Ivanange\Billing\Testing;

use InvalidArgumentException;
use Ivanange\Billing\Contracts\ChargesOnce;
use Ivanange\Billing\Contracts\PaymentProvider;
use Ivanange\Billing\Contracts\Refunds;
use Ivanange\Billing\Contracts\SignsWebhooks;
use Ivanange\Billing\Contracts\TestOnly;
use Ivanange\Billing\Data\ChargeResult;
use Ivanange\Billing\Data\PaymentIntent;
use Ivanange\Billing\Data\StartedCharge;
use Ivanange\Billing\Gateways\PaymentMethod;
use Ivanange\Billing\Gateways\SettingField;
use Ivanange\Billing\Models\GatewayInstance;
use Ivanange\Billing\Models\Payment;
use Ivanange\Billing\Testing\Concerns\SignsFakeWebhooks;

/** The online provider behind Billing::fake(). FakeBilling decides what happens to each charge. */
final readonly class FakeOnlineProvider implements ChargesOnce, PaymentProvider, Refunds, SignsWebhooks, TestOnly
{
    use SignsFakeWebhooks;

    public const string CARD = 'card';

    /**
     * The registry refuses to register it outside "testing". This is checked
     * again on each use, so a gateway left in a database takes no payment.
     */
    public function __construct(private FakeBilling $billing)
    {
        if (! app()->environment('testing')) {
            throw new InvalidArgumentException('The fake gateway can only be used while testing.');
        }
    }

    public static function key(): string
    {
        return 'fake';
    }

    public static function label(): string
    {
        return 'Fake gateway';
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
        return [new PaymentMethod(self::CARD, 'Card')];
    }

    public function start(GatewayInstance $instance, PaymentIntent $intent): StartedCharge
    {
        return $this->billing->start($intent);
    }

    public function verify(GatewayInstance $instance, string $reference): ChargeResult
    {
        return $this->billing->result($reference);
    }

    public function refund(GatewayInstance $instance, Payment $payment, ?int $amount = null): ChargeResult
    {
        return $this->billing->refund($payment, $amount);
    }
}
