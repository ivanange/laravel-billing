<?php

declare(strict_types=1);

namespace Ivanange\Billing\Tests\Feature\InPerson;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Ivanange\Billing\Data\CheckoutRequest;
use Ivanange\Billing\Data\DeviceRequest;
use Ivanange\Billing\Data\InPersonIntent;
use Ivanange\Billing\Data\StartedInPersonCharge;
use Ivanange\Billing\Enums\FailureReason;
use Ivanange\Billing\Enums\PaymentStatus;
use Ivanange\Billing\Exceptions\BillingException;
use Ivanange\Billing\Exceptions\GatewayError;
use Ivanange\Billing\Gateways\ProviderRegistry;
use Ivanange\Billing\Gateways\Providers\StripeTerminalProvider;
use Ivanange\Billing\Models\CoveragePeriod;
use Ivanange\Billing\Models\GatewayInstance;
use Ivanange\Billing\Models\Payment;
use Ivanange\Billing\Services\InPersonCheckout;
use Ivanange\Billing\Services\PaymentRefunder;
use Ivanange\Billing\Tests\Support\OnlineHelpers;
use Ivanange\Billing\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class StripeTerminalTest extends TestCase
{
    use OnlineHelpers;

    private const SECRET = 'whsec_fake';

    private GatewayInstance $desk;

    /** @var list<mixed> answers Stripe gives, in order */
    private array $answers = [];

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Http::fake(['api.stripe.com/*' => function () {
            $answer = array_shift($this->answers) ?? $this->fail('Unexpected call to Stripe.');

            return is_callable($answer) ? $answer() : $answer;
        }]);

        app(ProviderRegistry::class)->register(StripeTerminalProvider::class);
        $this->desk = $this->gateway([
            'name' => 'Front desk',
            'provider' => StripeTerminalProvider::key(),
            'credentials' => ['secret_key' => 'sk_test_fake', 'webhook_secret' => self::SECRET],
            'settings' => ['location' => 'tml_default'],
            'enabled_methods' => [StripeTerminalProvider::CARD_PRESENT],
        ]);
    }

    /**
     * @param  array<string, mixed>  $with
     * @return array<string, mixed>
     */
    private function intent(string $status, ?Payment $payment = null, array $with = []): array
    {
        return $with + [
            'id' => 'pi_1',
            'object' => 'payment_intent',
            'livemode' => false,
            'status' => $status,
            'amount' => 1500,
            'amount_received' => $status === 'succeeded' ? 1500 : 0,
            'currency' => 'ghs',
            'client_secret' => 'pi_1_secret_2',
            'last_payment_error' => null,
            'metadata' => $payment === null ? [] : ['payment_reference' => $payment->reference],
        ];
    }

    private function answer(mixed $body, int $status = 200): void
    {
        $this->answers[] = is_callable($body) ? $body : Http::response($body, $status);
    }

    private function refuse(string $code, int $status = 400): void
    {
        $this->answer(['error' => ['code' => $code, 'message' => "Refused: {$code}"]], $status);
    }

    private function checkout(): InPersonCheckout
    {
        return app(InPersonCheckout::class);
    }

    private function start(): StartedInPersonCharge
    {
        $price = $this->monthlyPrice();

        return $this->checkout()->start(new CheckoutRequest(
            billable: $this->member(),
            plan: $price->plan,
            price: $price,
            gateway: $this->desk,
            method: StripeTerminalProvider::CARD_PRESENT,
            email: 'ama@example.test',
        ));
    }

    private function startPayment(string $id = 'pi_1'): Payment
    {
        $this->answer($this->intent('requires_payment_method', with: ['id' => $id]));
        $this->start();

        return Payment::query()->latest('id')->firstOrFail();
    }

    private function paidPayment(): Payment
    {
        $payment = $this->startPayment();
        $this->answer($this->intent('succeeded', $payment));

        return $this->checkout()->refresh($payment)->refresh();
    }

    /** @param array<string, mixed> $event */
    private function postEvent(array $event, ?int $at = null, string $secret = self::SECRET, string $extra = ''): TestResponse
    {
        $body = (string) json_encode($event);
        $at ??= now()->getTimestamp();
        $signature = "t={$at},{$extra}v1=".hash_hmac('sha256', "{$at}.{$body}", $secret);

        return $this->call('POST', route('billing.webhooks', $this->desk->id), server: ['HTTP_STRIPE_SIGNATURE' => $signature, 'CONTENT_TYPE' => 'application/json'], content: $body);
    }

    /**
     * @param  array<string, mixed>  $charge
     * @return array<string, mixed>
     */
    private function event(string $type, array $charge, bool $live = false): array
    {
        return ['id' => 'evt_1', 'type' => $type, 'livemode' => $live, 'data' => ['object' => $charge]];
    }

    private function assertUnpaid(Payment $payment, PaymentStatus $status, ?FailureReason $reason = null): void
    {
        $payment->refresh();
        $this->assertSame([$status, $reason], [$payment->status, $payment->failureReason()]);
        $this->assertSame(0, CoveragePeriod::query()->count());
    }

    private function assertPaidOnce(Payment $payment): void
    {
        $this->assertSame(PaymentStatus::Confirmed, $payment->refresh()->status);
        $this->assertSame(1, CoveragePeriod::query()->count());
    }

    public function test_a_device_gets_a_token_and_its_location(): void
    {
        $this->answer(['object' => 'terminal.connection_token', 'secret' => 'pst_test_1']);
        $this->answer(['object' => 'terminal.connection_token', 'secret' => 'pst_test_2']);

        $this->assertSame(['connection_token' => 'pst_test_1', 'location' => 'tml_default'], $this->checkout()->openDevice($this->desk, new DeviceRequest)->clientData);
        $this->assertSame('tml_2', $this->checkout()->openDevice($this->desk, new DeviceRequest(location: 'tml_2'))->clientData['location']);
    }

    public function test_starting_sends_the_stored_price_and_gives_the_device_only_the_client_secret(): void
    {
        $this->answer($this->intent('requires_payment_method'));
        $started = $this->start();
        $payment = Payment::query()->sole();

        $this->assertSame(['payment_intent' => 'pi_1', 'client_secret' => 'pi_1_secret_2'], $started->clientData);
        $this->assertSame('pi_1', $payment->external_id);
        $this->assertStringNotContainsString('pi_1_secret_2', (string) json_encode($payment->getAttributes()));
        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://api.stripe.com/v1/payment_intents'
            && $request->hasHeader('Authorization', 'Bearer sk_test_fake')
            && $request->hasHeader('Stripe-Version')
            && $request->hasHeader('Idempotency-Key', 'billing-charge-'.$payment->reference)
            && $request['amount'] == 1500
            && $request['currency'] === 'ghs'
            && $request['allowed_payment_method_types'] === ['card_present']
            && $request['capture_method'] === 'automatic'
            && $request['metadata']['payment_reference'] === $payment->reference);
    }

    #[DataProvider('keysThatAreNotTestKeys')]
    public function test_only_a_test_key_is_ever_used(string $key): void
    {
        $this->desk->forceFill(['credentials' => ['secret_key' => $key, 'webhook_secret' => self::SECRET]])->save();

        try {
            $this->start();
            $this->fail('The key should have been refused.');
        } catch (BillingException $e) {
            $this->assertSame(__('billing::billing.errors.stripe_test_key_only'), $e->getMessage());
        }

        Http::assertNothingSent();
    }

    /** @return iterable<string, array{string}> */
    public static function keysThatAreNotTestKeys(): iterable
    {
        yield 'live secret' => ['sk_live_fake'];
        yield 'live restricted' => ['rk_live_fake'];
        yield 'publishable' => ['pk_test_fake'];
        yield 'empty' => [''];
    }

    public function test_nothing_works_in_production(): void
    {
        $payment = $this->paidPayment();
        $pending = $this->startPayment('pi_2');
        $sent = count(Http::recorded());
        $provider = app(StripeTerminalProvider::class);
        $this->app->detectEnvironment(fn (): string => 'production');

        try {
            foreach ([
                fn () => $provider->openDevice($this->desk, new DeviceRequest),
                fn () => $provider->startInPerson($this->desk, new InPersonIntent('ref', 1500, 'GHS', StripeTerminalProvider::CARD_PRESENT)),
                fn () => $provider->checkInPerson($this->desk, $pending),
                fn () => $provider->cancelInPerson($this->desk, $pending),
                fn () => $provider->refund($this->desk, $payment),
            ] as $call) {
                try {
                    $call();
                    $this->fail('The call should have been refused.');
                } catch (BillingException $e) {
                    $this->assertSame(__('billing::billing.errors.stripe_not_in_production'), $e->getMessage());
                }
            }

            $this->postEvent($this->event('payment_intent.succeeded', $this->intent('succeeded', $pending)))->assertUnauthorized();
        } finally {
            $this->app->detectEnvironment(fn (): string => 'testing');
        }

        $this->assertCount($sent, Http::recorded());
        $this->assertSame(PaymentStatus::Pending, $pending->refresh()->status);
    }

    public function test_an_answer_about_a_live_payment_is_refused(): void
    {
        $payment = $this->startPayment();
        $this->answer($this->intent('succeeded', $payment, ['livemode' => true]));

        try {
            $this->checkout()->refresh($payment);
            $this->fail('A live answer should have been refused.');
        } catch (GatewayError) {
            $this->assertUnpaid($payment, PaymentStatus::Pending);
        }
    }

    #[DataProvider('refusedCurrencies')]
    public function test_currencies_stripe_counts_differently_are_refused(string $currency): void
    {
        $this->expectExceptionMessage(__('billing::billing.errors.currency_not_supported', ['currency' => $currency]));

        app(StripeTerminalProvider::class)->startInPerson($this->desk, new InPersonIntent('ref', 500, $currency, StripeTerminalProvider::CARD_PRESENT));
    }

    /** @return iterable<string, array{string}> */
    public static function refusedCurrencies(): iterable
    {
        yield 'ISK' => ['ISK'];
        yield 'UGX' => ['UGX'];
    }

    public function test_a_charge_nobody_tried_stays_pending_then_a_decline_can_be_retried(): void
    {
        $payment = $this->startPayment();

        foreach (['requires_payment_method', 'requires_confirmation', 'requires_action', 'processing', 'requires_capture'] as $status) {
            $this->answer($this->intent($status, $payment));
            $this->checkout()->refresh($payment);
            $this->assertUnpaid($payment, PaymentStatus::Pending);
        }

        $this->answer($this->intent('requires_payment_method', $payment, ['last_payment_error' => ['message' => 'Your card was declined.']]));
        $this->checkout()->refresh($payment);
        $this->assertUnpaid($payment, PaymentStatus::Failed, FailureReason::Declined);

        $this->answer($this->intent('succeeded', $payment));
        $this->checkout()->refresh($payment);
        $this->assertPaidOnce($payment);
    }

    public function test_the_amount_received_must_match(): void
    {
        $payment = $this->startPayment();
        $this->answer($this->intent('succeeded', $payment, ['amount_received' => 100]));

        $this->checkout()->refresh($payment);

        $this->assertUnpaid($payment, PaymentStatus::Failed, FailureReason::AmountMismatch);
    }

    public function test_cancelling(): void
    {
        $payment = $this->startPayment();
        $this->answer($this->intent('canceled', $payment));

        $this->checkout()->cancel($payment);

        $this->assertUnpaid($payment, PaymentStatus::Failed, FailureReason::Cancelled);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST' && str_ends_with($request->url(), '/payment_intents/pi_1/cancel'));
    }

    public function test_a_cancel_that_arrives_too_late_confirms_the_payment(): void
    {
        $payment = $this->startPayment();
        $this->refuse('payment_intent_unexpected_state');
        $this->answer($this->intent('succeeded', $payment));

        $this->checkout()->cancel($payment);

        $this->assertPaidOnce($payment);
    }

    public function test_a_refused_cancel_of_an_open_charge_changes_nothing(): void
    {
        $payment = $this->startPayment();
        $this->refuse('payment_intent_unexpected_state');
        $this->answer($this->intent('requires_payment_method', $payment, ['last_payment_error' => ['message' => 'Declined.']]));

        try {
            $this->checkout()->cancel($payment);
            $this->fail('The cancel should have failed.');
        } catch (GatewayError) {
            $this->assertUnpaid($payment, PaymentStatus::Pending);
        }
    }

    public function test_webhooks_settle_the_payment_once(): void
    {
        $payment = $this->startPayment();
        $declined = $this->intent('requires_payment_method', $payment, ['last_payment_error' => ['message' => 'Declined.']]);

        $this->postEvent($this->event('payment_intent.payment_failed', $declined))->assertOk();
        $this->assertUnpaid($payment, PaymentStatus::Failed, FailureReason::Declined);

        // An old secret's signature may come first while a secret is being rolled.
        $paid = $this->event('payment_intent.succeeded', $this->intent('succeeded', $payment));
        $this->postEvent($paid, extra: 'v1=0ld,v0=ignored,')->assertOk();
        $this->postEvent($paid)->assertOk();
        $this->postEvent($this->event('payment_intent.payment_failed', $declined))->assertOk();

        $this->assertPaidOnce($payment);
    }

    public function test_other_events_are_ignored(): void
    {
        $payment = $this->startPayment();

        $this->postEvent($this->event('charge.updated', ['id' => 'ch_1']))->assertOk();
        $this->postEvent($this->event('payment_intent.succeeded', $this->intent('succeeded', null, ['id' => 'pi_of_another_app'])))->assertOk();

        $this->assertUnpaid($payment, PaymentStatus::Pending);
    }

    public function test_wrong_old_and_live_webhooks_are_rejected(): void
    {
        $payment = $this->startPayment();
        $paid = $this->event('payment_intent.succeeded', $this->intent('succeeded', $payment));
        $now = now()->getTimestamp();

        $this->postEvent($paid, secret: 'whsec_other')->assertUnauthorized();
        $this->postEvent($paid, at: $now - 301)->assertUnauthorized();
        $this->postEvent($paid, at: $now + 301)->assertUnauthorized();
        $this->postEvent($this->event('payment_intent.succeeded', $this->intent('succeeded', $payment), live: true))->assertUnauthorized();
        $this->postEvent($this->event('payment_intent.succeeded', $this->intent('succeeded', $payment, ['livemode' => true])))->assertUnauthorized();
        $this->postJson(route('billing.webhooks', $this->desk->id), $paid)->assertUnauthorized();

        $this->assertUnpaid($payment, PaymentStatus::Pending);
    }

    public function test_a_gateway_without_a_webhook_secret_accepts_no_webhook(): void
    {
        $payment = $this->startPayment();
        $this->desk->forceFill(['credentials' => ['secret_key' => 'sk_test_fake']])->save();

        $this->postEvent($this->event('payment_intent.succeeded', $this->intent('succeeded', $payment)), secret: '')->assertUnauthorized();

        $this->assertUnpaid($payment, PaymentStatus::Pending);
    }

    public function test_a_refund(): void
    {
        $payment = $this->paidPayment();
        $this->answer(['id' => 're_1', 'status' => 'succeeded', 'amount' => 1500, 'currency' => 'ghs']);

        app(PaymentRefunder::class)->refund($payment, null);

        $this->assertSame(PaymentStatus::Refunded, $payment->refresh()->status);
        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/refunds') && $request['payment_intent'] === 'pi_1');
    }

    #[DataProvider('refundAnswersThatSettleNothing')]
    public function test_an_unclear_refund_stays_in_progress(mixed $body, int $status): void
    {
        $payment = $this->paidPayment();
        $this->answer($body, $status);

        try {
            app(PaymentRefunder::class)->refund($payment, null);
            $this->fail('The refund should not have completed.');
        } catch (BillingException) {
            $this->assertSame(PaymentStatus::Refunding, $payment->refresh()->status);
        }
    }

    /** @return iterable<string, array{mixed, int}> */
    public static function refundAnswersThatSettleNothing(): iterable
    {
        yield 'pending' => [['id' => 're_1', 'status' => 'pending'], 200];
        yield 'requires action' => [['id' => 're_1', 'status' => 'requires_action'], 200];
        yield 'already refunded' => [['error' => ['code' => 'charge_already_refunded']], 400];
        yield 'unreadable' => ['<html>', 200];
        foreach ([408, 409, 429, 500, 503] as $status) {
            yield "HTTP {$status}" => [['error' => ['message' => 'x']], $status];
        }
        yield 'no answer' => [static fn () => throw new ConnectionException('Timed out.'), 0];
    }

    public function test_a_refused_refund_can_be_tried_again_with_a_new_key(): void
    {
        $payment = $this->paidPayment();
        $this->refuse('insufficient_funds');

        try {
            app(PaymentRefunder::class)->refund($payment, null);
            $this->fail('The refund should have been refused.');
        } catch (GatewayError) {
            $this->assertSame(PaymentStatus::Confirmed, $payment->refresh()->status);
        }

        $this->travel(1)->minutes();
        $this->answer(['id' => 're_1', 'status' => 'succeeded']);
        app(PaymentRefunder::class)->refund($payment, null);

        $keys = Http::recorded(fn (Request $request): bool => str_ends_with($request->url(), '/refunds'))
            ->map(fn (array $pair): string => $pair[0]->header('Idempotency-Key')[0]);
        $this->assertCount(2, $keys->unique());
        $this->assertSame(PaymentStatus::Refunded, $payment->refresh()->status);
    }
}
