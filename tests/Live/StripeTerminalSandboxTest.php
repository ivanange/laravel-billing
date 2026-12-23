<?php

declare(strict_types=1);

namespace Ivanange\Billing\Tests\Live;

use Ivanange\Billing\Data\DeviceRequest;
use Ivanange\Billing\Data\InPersonIntent;
use Ivanange\Billing\Enums\ChargeStatus;
use Ivanange\Billing\Gateways\ProviderRegistry;
use Ivanange\Billing\Gateways\Providers\StripeTerminalProvider;
use Ivanange\Billing\Models\Payment;
use Ivanange\Billing\Tests\TestCase;

/**
 * Opt-in: talks to the real Stripe API in test mode. Runs only when
 * STRIPE_TEST_SECRET (an sk_test_ or rk_test_ key) is set.
 *
 *   STRIPE_TEST_SECRET=sk_test_xxx STRIPE_TEST_CURRENCY=cad vendor/bin/phpunit tests/Live
 */
class StripeTerminalSandboxTest extends TestCase
{
    public function test_open_start_check_and_cancel_against_the_sandbox(): void
    {
        $secret = (string) getenv('STRIPE_TEST_SECRET');

        if ($secret === '') {
            $this->markTestSkipped('Set STRIPE_TEST_SECRET to run the live Stripe sandbox test.');
        }

        app(ProviderRegistry::class)->register(StripeTerminalProvider::class);
        $currency = strtoupper((string) (getenv('STRIPE_TEST_CURRENCY') ?: 'usd'));
        $instance = $this->gateway([
            'name' => 'Stripe sandbox',
            'provider' => StripeTerminalProvider::key(),
            'credentials' => ['secret_key' => $secret, 'webhook_secret' => 'unused'],
            'enabled_methods' => [StripeTerminalProvider::CARD_PRESENT],
        ]);
        $provider = app(StripeTerminalProvider::class);

        $this->assertNotEmpty($provider->openDevice($instance, new DeviceRequest)->clientData['connection_token']);

        $intent = new InPersonIntent('BIL-LIVE-'.bin2hex(random_bytes(6)), 1500, $currency, StripeTerminalProvider::CARD_PRESENT);
        $started = $provider->startInPerson($instance, $intent);
        $this->assertSame($started->externalId, $provider->startInPerson($instance, $intent)->externalId, 'the same reference must not create a second charge');

        // Nobody tapped a card.
        $payment = new Payment(['reference' => $intent->reference]);
        $payment->external_id = $started->externalId;
        $checked = $provider->checkInPerson($instance, $payment);
        $this->assertSame([ChargeStatus::Pending, $intent->reference], [$checked->status, $checked->reference]);

        $this->assertSame(ChargeStatus::Failed, $provider->cancelInPerson($instance, $payment)->status);
        $this->assertSame(ChargeStatus::Failed, $provider->cancelInPerson($instance, $payment)->status, 'cancelling twice is harmless');
    }
}
