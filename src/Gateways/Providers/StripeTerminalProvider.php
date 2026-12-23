<?php

declare(strict_types=1);

namespace Ivanange\Billing\Gateways\Providers;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Ivanange\Billing\Contracts\CancelsInPerson;
use Ivanange\Billing\Contracts\ChargesInPerson;
use Ivanange\Billing\Contracts\PaymentProvider;
use Ivanange\Billing\Contracts\Refunds;
use Ivanange\Billing\Contracts\SignsWebhooks;
use Ivanange\Billing\Data\ChargeResult;
use Ivanange\Billing\Data\DeviceRequest;
use Ivanange\Billing\Data\DeviceSession;
use Ivanange\Billing\Data\InPersonIntent;
use Ivanange\Billing\Data\StartedInPersonCharge;
use Ivanange\Billing\Enums\ChargeStatus;
use Ivanange\Billing\Exceptions\BillingException;
use Ivanange\Billing\Exceptions\GatewayError;
use Ivanange\Billing\Exceptions\GatewayNotOffered;
use Ivanange\Billing\Exceptions\GatewayOutcomeUnknown;
use Ivanange\Billing\Exceptions\InvalidWebhook;
use Ivanange\Billing\Gateways\PaymentMethod;
use Ivanange\Billing\Gateways\SettingField;
use Ivanange\Billing\Models\GatewayInstance;
use Ivanange\Billing\Models\Payment;

/**
 * Stripe Terminal, on a device running Stripe's SDK (Tap to Pay included).
 * A proof of concept: test keys only, and never in production.
 *
 * @see https://docs.stripe.com/terminal/payments/collect-card-payment
 */
final readonly class StripeTerminalProvider implements CancelsInPerson, ChargesInPerson, PaymentProvider, Refunds, SignsWebhooks
{
    public const string CARD_PRESENT = 'card_present';

    private const string API = 'https://api.stripe.com/v1/';

    /** Pinned, or Stripe would use the account's default and answers could change shape. */
    private const string API_VERSION = '2026-12-16.endive';

    private const array WEBHOOK_EVENTS = ['payment_intent.succeeded', 'payment_intent.payment_failed', 'payment_intent.canceled'];

    private const int WEBHOOK_TOLERANCE_SECONDS = 300;

    /** Zero-decimal here, two decimals at Stripe: the amount would be a hundredth of the price. */
    private const array REFUSED_CURRENCIES = ['ISK', 'UGX'];

    public function __construct(private Factory $http, private Application $app) {}

    public static function key(): string
    {
        return 'stripe_terminal';
    }

    public static function label(): string
    {
        return __('billing::billing.providers.stripe_terminal');
    }

    public static function credentialFields(): array
    {
        return [
            new SettingField('secret_key', SettingField::SECRET, 'billing::billing.stripe_terminal.secret_key', required: true, helpKey: 'billing::billing.stripe_terminal.secret_key_help'),
            new SettingField('webhook_secret', SettingField::SECRET, 'billing::billing.stripe_terminal.webhook_secret', required: true, helpKey: 'billing::billing.stripe_terminal.webhook_secret_help'),
        ];
    }

    public static function settingFields(): array
    {
        return [
            new SettingField('location', SettingField::TEXT, 'billing::billing.stripe_terminal.location', helpKey: 'billing::billing.stripe_terminal.location_help'),
        ];
    }

    public static function methods(): array
    {
        return [new PaymentMethod(self::CARD_PRESENT, 'billing::billing.methods.card_present')];
    }

    public function openDevice(GatewayInstance $instance, DeviceRequest $request): DeviceSession
    {
        $token = $this->read($this->send($instance, 'POST', 'terminal/connection_tokens'))['secret'] ?? null;

        if (! is_string($token)) {
            throw GatewayError::from('Stripe returned no connection token.');
        }

        return new DeviceSession(array_filter([
            'connection_token' => $token,
            'location' => $request->location ?? $instance->setting('location'),
        ]));
    }

    public function startInPerson(GatewayInstance $instance, InPersonIntent $intent): StartedInPersonCharge
    {
        if (in_array(strtoupper($intent->currency), self::REFUSED_CURRENCIES, true)) {
            throw GatewayNotOffered::because('currency_not_supported', ['currency' => strtoupper($intent->currency)]);
        }

        $charge = $this->readCharge($this->send($instance, 'POST', 'payment_intents', array_filter([
            'amount' => $intent->amount,
            'currency' => strtolower($intent->currency),
            'allowed_payment_method_types' => [self::CARD_PRESENT],
            'capture_method' => 'automatic',
            'description' => $intent->description,
            'metadata' => ['payment_reference' => $intent->reference] + $intent->metadata,
        ], fn (mixed $value): bool => $value !== null), 'billing-charge-'.$intent->reference));

        $secret = $charge['client_secret'] ?? null;

        if (! is_string($secret)) {
            throw GatewayError::from('Stripe returned no client secret.');
        }

        return new StartedInPersonCharge(
            reference: $intent->reference,
            clientData: ['payment_intent' => $charge['id'], 'client_secret' => $secret],
            externalId: $charge['id'],
        );
    }

    public function checkInPerson(GatewayInstance $instance, Payment $payment): ChargeResult
    {
        return $this->toResult($this->readCharge($this->send($instance, 'GET', $this->chargePath($payment))));
    }

    public function cancelInPerson(GatewayInstance $instance, Payment $payment): ChargeResult
    {
        try {
            $charge = $this->readCharge($this->send($instance, 'POST', $this->chargePath($payment).'/cancel'));
        } catch (GatewayOutcomeUnknown $e) {
            throw $e;
        } catch (GatewayError $refusal) {
            // Stripe refuses when the card was already charged, or the charge already cancelled.
            $charge = $this->readCharge($this->send($instance, 'GET', $this->chargePath($payment)));

            if (! in_array($charge['status'] ?? null, ['succeeded', 'canceled'], true)) {
                throw $refusal;
            }
        }

        return $this->toResult($charge);
    }

    public function refund(GatewayInstance $instance, Payment $payment, ?int $amount = null): ChargeResult
    {
        // Stripe replays the first answer to a key, errors included: a refund tried again later needs its own.
        $key = 'billing-refund-'.$payment->reference.'-'.$payment->refund_started_at?->getTimestamp();

        $response = $this->send($instance, 'POST', 'refunds', array_filter([
            'payment_intent' => $this->externalId($payment),
            'amount' => $amount,
        ], fn (mixed $value): bool => $value !== null), $key);

        if ($response->json('error.code') === 'charge_already_refunded') {
            throw GatewayOutcomeUnknown::from('Stripe says this charge was already refunded.');
        }

        $refund = $this->read($response);

        return new ChargeResult(
            status: match ($refund['status'] ?? null) {
                'succeeded' => ChargeStatus::Succeeded,
                'failed', 'canceled' => ChargeStatus::Failed,
                default => ChargeStatus::Pending,
            },
            reference: (string) $payment->reference,
            amount: is_int($refund['amount'] ?? null) ? $refund['amount'] : null,
            currency: is_string($refund['currency'] ?? null) ? strtoupper($refund['currency']) : null,
            externalId: is_string($refund['id'] ?? null) ? $refund['id'] : null,
            message: is_string($refund['failure_reason'] ?? null) ? $refund['failure_reason'] : null,
        );
    }

    public function parseWebhook(GatewayInstance $instance, Request $request): ?ChargeResult
    {
        $body = $request->getContent();
        $this->assertSigned($body, (string) $request->header('Stripe-Signature', ''), (string) data_get($instance->credentials, 'webhook_secret', ''));

        $event = json_decode($body, true);

        if (! is_array($event) || ($event['livemode'] ?? null) !== false || $this->app->environment('production')) {
            throw InvalidWebhook::payload();
        }

        if (! in_array($event['type'] ?? null, self::WEBHOOK_EVENTS, true)) {
            return null;
        }

        $charge = data_get($event, 'data.object');

        if (! is_array($charge) || ! is_string($charge['id'] ?? null) || ($charge['livemode'] ?? null) !== false) {
            throw InvalidWebhook::payload();
        }

        return $this->toResult($charge);
    }

    /** @see https://docs.stripe.com/webhooks#verify-manually */
    private function assertSigned(string $body, string $header, #[\SensitiveParameter] string $secret): void
    {
        $timestamp = '';
        $signatures = [];

        foreach (explode(',', $header) as $part) {
            [$name, $value] = array_pad(explode('=', trim($part), 2), 2, '');

            if ($name === 't') {
                $timestamp = $value;
            } elseif ($name === 'v1') {
                $signatures[] = $value;
            }
        }

        if ($secret === '' || ! ctype_digit($timestamp)) {
            throw InvalidWebhook::signature();
        }

        $expected = hash_hmac('sha256', $timestamp.'.'.$body, $secret);
        $matches = array_filter($signatures, fn (string $signature): bool => hash_equals($expected, $signature));

        if ($matches === [] || abs(Carbon::now()->getTimestamp() - (int) $timestamp) > self::WEBHOOK_TOLERANCE_SECONDS) {
            throw InvalidWebhook::signature();
        }
    }

    /** @param array<string, mixed> $parameters */
    private function send(GatewayInstance $instance, string $method, string $path, array $parameters = [], ?string $idempotencyKey = null): Response
    {
        if ($this->app->environment('production')) {
            throw BillingException::because('stripe_not_in_production');
        }

        $key = (string) data_get($instance->credentials, 'secret_key', '');

        if (preg_match('/^(sk|rk)_test_/', $key) !== 1) {
            throw BillingException::because('stripe_test_key_only');
        }

        $request = $this->http
            ->withToken($key)
            ->withHeaders(array_filter(['Stripe-Version' => self::API_VERSION, 'Idempotency-Key' => $idempotencyKey]))
            ->timeout((int) config('billing.online.http_timeout', 30))
            ->asForm();

        try {
            return $method === 'GET' ? $request->get(self::API.$path) : $request->post(self::API.$path, $parameters);
        } catch (ConnectionException|RequestException $e) {
            throw GatewayOutcomeUnknown::from($e->getMessage(), $e);
        }
    }

    /** @return array<string, mixed> */
    private function read(Response $response): array
    {
        $data = $response->json();
        $status = $response->status();

        if (! is_array($data) || $response->serverError() || in_array($status, [408, 409, 429], true)) {
            throw GatewayOutcomeUnknown::from("Stripe: HTTP {$status}, no usable answer.");
        }

        if (! $response->successful()) {
            throw GatewayError::from((string) data_get($data, 'error.message', "Stripe: HTTP {$status}."));
        }

        return $data;
    }

    /** @return array<string, mixed> */
    private function readCharge(Response $response): array
    {
        $charge = $this->read($response);

        if (! is_string($charge['id'] ?? null) || ($charge['livemode'] ?? null) !== false) {
            throw GatewayError::from('Stripe did not answer with a test-mode PaymentIntent.');
        }

        return $charge;
    }

    /** @param array<string, mixed> $charge a PaymentIntent */
    private function toResult(array $charge): ChargeResult
    {
        $declined = data_get($charge, 'last_payment_error') !== null;

        $status = match ($charge['status'] ?? null) {
            'succeeded' => ChargeStatus::Succeeded,
            'canceled' => ChargeStatus::Failed,
            // Also the state of a charge nobody has tried yet: only the error tells a decline.
            'requires_payment_method' => $declined ? ChargeStatus::Failed : ChargeStatus::Pending,
            default => ChargeStatus::Pending,
        };

        $amount = $charge[$status === ChargeStatus::Succeeded ? 'amount_received' : 'amount'] ?? null;
        $reference = data_get($charge, 'metadata.payment_reference');
        $message = data_get($charge, 'last_payment_error.message');

        return new ChargeResult(
            status: $status,
            reference: is_string($reference) ? $reference : (string) $charge['id'],
            amount: is_int($amount) ? $amount : null,
            currency: is_string($charge['currency'] ?? null) ? strtoupper($charge['currency']) : null,
            externalId: (string) $charge['id'],
            message: is_string($message) ? $message : null,
        );
    }

    private function chargePath(Payment $payment): string
    {
        return 'payment_intents/'.rawurlencode($this->externalId($payment));
    }

    private function externalId(Payment $payment): string
    {
        return $payment->external_id ?? throw GatewayError::from('This payment has no Stripe PaymentIntent id.');
    }
}
