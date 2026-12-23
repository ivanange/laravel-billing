<?php

declare(strict_types=1);

namespace Ivanange\Billing\Testing;

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Ivanange\Billing\Data\ChargeResult;
use Ivanange\Billing\Data\InPersonIntent;
use Ivanange\Billing\Data\StartedInPersonCharge;
use Ivanange\Billing\Enums\ChargeStatus;
use Ivanange\Billing\Exceptions\GatewayError;
use Ivanange\Billing\Exceptions\GatewayOutcomeUnknown;
use Ivanange\Billing\Gateways\ProviderRegistry;
use Ivanange\Billing\Models\GatewayInstance;
use Ivanange\Billing\Models\Payment;
use LogicException;
use Symfony\Component\HttpFoundation\Response;

/**
 * A card terminal a test can script. State lives in memory; there is no
 * randomness, clock or network, so every run gives the same result.
 */
final class FakeTerminal
{
    /** @var array<string, array{external_id: string, amount: int, currency: string, status: ChargeStatus, message: ?string, cancelled: bool, refunded: int}> */
    private array $charges = [];

    private ?string $startFailure = null;

    private ?string $answerFailure = null;

    /** Refused by the registry outside the testing environment. */
    public static function install(): self
    {
        app(ProviderRegistry::class)->register(FakeInPersonProvider::class);

        return app()->instance(self::class, new self);
    }

    /** The customer's card is charged. Pass an amount or currency to charge the wrong one. */
    public function approve(Payment|string $payment, ?int $amount = null, ?string $currency = null): void
    {
        $reference = $this->open($payment);

        $this->charges[$reference]['status'] = ChargeStatus::Succeeded;
        $this->charges[$reference]['message'] = null;
        $this->charges[$reference]['amount'] = $amount ?? $this->charges[$reference]['amount'];
        $this->charges[$reference]['currency'] = $currency ?? $this->charges[$reference]['currency'];
    }

    /** The card is refused. The customer may try again: approve() still works afterwards. */
    public function decline(Payment|string $payment, string $message = 'Card declined.'): void
    {
        $reference = $this->open($payment);

        $this->charges[$reference]['status'] = ChargeStatus::Failed;
        $this->charges[$reference]['message'] = $message;
    }

    /** Nobody answers in time. The outcome is unknown, so the charge stays pending. */
    public function timeOut(Payment|string $payment): void
    {
        $reference = $this->open($payment);

        $this->charges[$reference]['status'] = ChargeStatus::Pending;
        $this->charges[$reference]['message'] = 'The terminal timed out.';
    }

    /** The next charge fails to start. */
    public function failToStart(string $message = 'The terminal is unreachable.'): void
    {
        $this->startFailure = $message;
    }

    /** The next check or cancellation gets no answer. The charge itself does not change. */
    public function failToAnswer(string $message = 'The provider did not answer.'): void
    {
        $this->answerFailure = $message;
    }

    /** A signed webhook with the charge as it is now. Send it later, twice or out of order. */
    public function webhook(GatewayInstance $gateway, Payment|string $payment): Request
    {
        $result = $this->result($payment);

        $body = json_encode([
            'event' => FakeInPersonProvider::CHARGE_UPDATED,
            'data' => [
                'reference' => $result->reference,
                'external_id' => $result->externalId,
                'status' => $result->status->value,
                'amount' => $result->amount,
                'currency' => $result->currency,
                'message' => $result->message,
            ],
        ], JSON_THROW_ON_ERROR);

        $secret = (string) data_get($gateway->credentials, 'webhook_secret', '');

        $request = Request::create(route('billing.webhooks', $gateway), 'POST', server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
        ], content: $body);
        $request->headers->set(FakeInPersonProvider::SIGNATURE_HEADER, FakeInPersonProvider::sign($body, $secret));

        return $request;
    }

    /** Deliver a webhook through the application's real route. */
    public function send(Request $webhook): Response
    {
        return app(Kernel::class)->handle(clone $webhook);
    }

    /** @internal Called by the provider. */
    public function start(InPersonIntent $intent): StartedInPersonCharge
    {
        if ($this->startFailure !== null) {
            $message = $this->startFailure;
            $this->startFailure = null;

            throw GatewayError::from($message);
        }

        $this->charges[$intent->reference] ??= [
            'external_id' => 'fake_charge_'.(count($this->charges) + 1),
            'amount' => $intent->amount,
            'currency' => $intent->currency,
            'status' => ChargeStatus::Pending,
            'message' => null,
            'cancelled' => false,
            'refunded' => 0,
        ];

        $externalId = $this->charges[$intent->reference]['external_id'];

        return new StartedInPersonCharge($intent->reference, ['client_secret' => $externalId.'_secret'], $externalId);
    }

    /** @internal Called by the provider. */
    /** @internal Throws once after failToAnswer(). */
    public function answer(): void
    {
        if ($this->answerFailure !== null) {
            $message = $this->answerFailure;
            $this->answerFailure = null;

            throw GatewayOutcomeUnknown::from($message);
        }
    }

    public function result(Payment|string $payment): ChargeResult
    {
        $reference = $this->known($payment);
        $charge = $this->charges[$reference];

        return new ChargeResult(
            status: $charge['status'],
            reference: $reference,
            amount: $charge['amount'],
            currency: $charge['currency'],
            externalId: $charge['external_id'],
            message: $charge['message'],
        );
    }

    /** @internal Called by the provider. Cancel through the real service. */
    public function cancel(Payment $payment): ChargeResult
    {
        $reference = $this->known($payment);

        if ($this->charges[$reference]['status'] !== ChargeStatus::Succeeded) {
            $this->charges[$reference]['status'] = ChargeStatus::Failed;
            $this->charges[$reference]['message'] = 'Cancelled.';
            $this->charges[$reference]['cancelled'] = true;
        }

        return $this->result($reference);
    }

    /** @internal Called by the provider. */
    public function refund(Payment $payment, ?int $amount): ChargeResult
    {
        $reference = $this->known($payment);
        $charge = $this->charges[$reference];
        $left = $charge['status'] === ChargeStatus::Succeeded ? $charge['amount'] - $charge['refunded'] : 0;
        $amount ??= $left;

        if ($amount <= 0 || $amount > $left) {
            throw GatewayError::from('The refund is larger than what is left of the charge.');
        }

        $this->charges[$reference]['refunded'] += $amount;

        return new ChargeResult(
            status: ChargeStatus::Succeeded,
            reference: $reference,
            amount: $amount,
            currency: $charge['currency'],
            externalId: $charge['external_id'],
        );
    }

    /** A charge the customer can still act on. */
    private function open(Payment|string $payment): string
    {
        $reference = $this->known($payment);

        if ($this->charges[$reference]['cancelled']) {
            throw new LogicException("The charge [{$reference}] was cancelled.");
        }

        if ($this->charges[$reference]['status'] === ChargeStatus::Succeeded) {
            throw new LogicException("The charge [{$reference}] was already approved.");
        }

        return $reference;
    }

    private function known(Payment|string $payment): string
    {
        $reference = $payment instanceof Payment ? (string) $payment->reference : $payment;

        if (! isset($this->charges[$reference])) {
            throw new LogicException("The terminal has no charge [{$reference}].");
        }

        return $reference;
    }
}
