<?php

declare(strict_types=1);

namespace Ivanange\Billing\Tests\Feature\Online;

use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use Ivanange\Billing\Contracts\SignsWebhooks;
use Ivanange\Billing\Enums\PaymentStatus;
use Ivanange\Billing\Events\PaymentConfirmed;
use Ivanange\Billing\Events\WebhookHandled;
use Ivanange\Billing\Events\WebhookReceived;
use Ivanange\Billing\Gateways\Providers\HubtelProvider;
use Ivanange\Billing\Gateways\Providers\NotchPayProvider;
use Ivanange\Billing\Gateways\Providers\PaystackProvider;
use Ivanange\Billing\Gateways\Providers\StripeTerminalProvider;
use Ivanange\Billing\Models\GatewayInstance;
use Ivanange\Billing\Tests\Support\OnlineHelpers;
use Ivanange\Billing\Tests\TestCase;
use RuntimeException;

class WebhookEventsTest extends TestCase
{
    use OnlineHelpers;

    private const SECRET = 'sk_test_hook';

    private function send(GatewayInstance $instance, string $reference, string $event = 'charge.success', ?string $signature = null): TestResponse
    {
        [$body, $valid] = $this->paystackWebhook(self::SECRET, $reference, event: $event);

        return $this->call('POST', route('billing.webhooks', $instance->id), server: [
            'HTTP_X_PAYSTACK_SIGNATURE' => $signature ?? $valid, 'CONTENT_TYPE' => 'application/json',
        ], content: $body);
    }

    public function test_both_events_fire_after_the_payment_is_settled(): void
    {
        $instance = $this->paystack(secret: self::SECRET);
        $payment = $this->startCheckout(gateway: $instance);
        $seen = [];
        Event::listen(function (WebhookReceived $e) use (&$seen, $payment): void {
            $seen[] = ['received', $e->signed, $e->payload['event'], $payment->refresh()->status];
        });
        Event::listen(function (WebhookHandled $e) use (&$seen, $payment): void {
            $seen[] = ['handled', $e->payment->is($payment), $e->result->reference, $e->payment->status];
        });

        $this->send($instance, (string) $payment->reference)->assertOk();

        $this->assertSame([
            ['received', true, 'charge.success', PaymentStatus::Confirmed],
            ['handled', true, $payment->reference, PaymentStatus::Confirmed],
        ], $seen);
    }

    public function test_an_ignored_event_or_an_unknown_reference_is_received_but_not_handled(): void
    {
        $instance = $this->paystack(secret: self::SECRET);
        $payment = $this->startCheckout(gateway: $instance);
        Event::fake([WebhookReceived::class, WebhookHandled::class]);

        $this->send($instance, (string) $payment->reference, 'transfer.success')->assertOk();
        $this->send($instance, 'BIL-UNKNOWN')->assertOk();

        Event::assertDispatchedTimes(WebhookReceived::class, 2);
        Event::assertNotDispatched(WebhookHandled::class);
    }

    public function test_a_bad_signature_fires_nothing(): void
    {
        $instance = $this->paystack(secret: self::SECRET);
        Event::fake([WebhookReceived::class, WebhookHandled::class]);

        $this->send($instance, 'BIL-X', signature: 'forged')->assertStatus(401);

        Event::assertNotDispatched(WebhookReceived::class);
        Event::assertNotDispatched(WebhookHandled::class);
    }

    public function test_a_failing_listener_does_not_undo_the_payment_and_the_retry_confirms_nothing_twice(): void
    {
        $instance = $this->paystack(secret: self::SECRET);
        $payment = $this->startCheckout(gateway: $instance);
        $confirmed = 0;
        $fail = true;
        Event::listen(function (PaymentConfirmed $e) use (&$confirmed): void {
            $confirmed++;
        });
        Event::listen(function (WebhookReceived $e) use (&$fail): void {
            if ($fail) {
                throw new RuntimeException('listener failed');
            }
        });

        $this->send($instance, (string) $payment->reference)->assertStatus(500);
        $this->assertSame(PaymentStatus::Confirmed, $payment->refresh()->status);

        $fail = false;
        $this->send($instance, (string) $payment->reference)->assertOk();

        $this->assertSame(1, $confirmed);
        $this->assertCount(1, $payment->refresh()->coveragePeriods);
    }

    public function test_hubtel_is_reported_as_unsigned_and_the_other_drivers_as_signed(): void
    {
        Event::fake([WebhookReceived::class]);

        $this->postJson(route('billing.webhooks', $this->hubtel()->id), ['Data' => ['ClientReference' => 'BIL-X']])->assertOk();

        Event::assertDispatched(fn (WebhookReceived $e): bool => ! $e->signed && $e->payload['Data']['ClientReference'] === 'BIL-X');
        foreach ([PaystackProvider::class, NotchPayProvider::class, StripeTerminalProvider::class] as $driver) {
            $this->assertTrue(is_subclass_of($driver, SignsWebhooks::class), $driver);
        }
        $this->assertFalse(is_subclass_of(HubtelProvider::class, SignsWebhooks::class));
    }

    public function test_a_queued_event_does_not_carry_the_gateways_credentials(): void
    {
        $instance = $this->paystack(secret: self::SECRET);
        $instance->delete();

        $stored = serialize(new WebhookReceived($instance, ['event' => 'x'], true));

        $this->assertStringNotContainsString('credentials', $stored);
        $this->assertTrue(unserialize($stored)->instance->is($instance), 'a deleted gateway can still be restored');
    }
}
