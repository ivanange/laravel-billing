<?php

declare(strict_types=1);

namespace Ivanange\Billing\Services;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Str;
use Ivanange\Billing\Contracts\CancelsInPerson;
use Ivanange\Billing\Contracts\ChargesInPerson;
use Ivanange\Billing\Data\ChargeResult;
use Ivanange\Billing\Data\CheckoutRequest;
use Ivanange\Billing\Data\DeviceRequest;
use Ivanange\Billing\Data\DeviceSession;
use Ivanange\Billing\Data\InPersonIntent;
use Ivanange\Billing\Data\StartedInPersonCharge;
use Ivanange\Billing\Enums\FailureReason;
use Ivanange\Billing\Enums\PaymentStatus;
use Ivanange\Billing\Exceptions\BillingException;
use Ivanange\Billing\Exceptions\GatewayError;
use Ivanange\Billing\Exceptions\GatewayNotOffered;
use Ivanange\Billing\Exceptions\InvalidPaymentTransition;
use Ivanange\Billing\Models\GatewayInstance;
use Ivanange\Billing\Models\Payment;
use Ivanange\Billing\Services\Concerns\StartsCheckouts;
use Throwable;

/**
 * Takes a card payment on a phone or a terminal.
 *
 * The device never decides anything: the amount comes from the saved price and
 * the outcome from the provider. The client data returned here is secret. Pass it
 * to the device; do not store or log it.
 */
final class InPersonCheckout
{
    use StartsCheckouts;

    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly OnlinePaymentSettler $settler,
    ) {}

    public function openDevice(GatewayInstance $gateway, DeviceRequest $request): DeviceSession
    {
        if (! $gateway->is_active || $gateway->trashed()) {
            throw GatewayNotOffered::because('gateway_inactive');
        }

        $provider = $this->provider($gateway);

        try {
            return $provider->openDevice($gateway, $request);
        } catch (Throwable $e) {
            throw $this->gatewayError($e);
        }
    }

    public function start(CheckoutRequest $request, ?string $deviceId = null): StartedInPersonCharge
    {
        $provider = $this->provider($request->gateway);
        $this->assertSellable($request);

        $payment = $this->createPending($request, 'former_plan', ['channel' => 'in_person']);

        try {
            $started = $provider->startInPerson($request->gateway, new InPersonIntent(
                reference: (string) $payment->reference,
                amount: $payment->amount,
                currency: $payment->currency,
                method: $request->method,
                deviceId: $deviceId,
                description: Str::limit($request->plan->name.' – '.$request->price->label, 100, ''),
                metadata: ['payment_id' => $payment->getKey()],
            ));
        } catch (Throwable $e) {
            $this->markStartFailed($payment, $e);

            throw $this->gatewayError($e);
        }

        if ($started->externalId !== null) {
            $payment->forceFill(['external_id' => $started->externalId])->save();
        }

        return $started;
    }

    /** Asks the provider for the outcome. Call it before trying the card again. */
    public function refresh(Payment $payment): Payment
    {
        $gateway = $this->gatewayOf($payment);
        $provider = $this->provider($gateway);

        try {
            $result = $provider->checkInPerson($gateway, $payment);
        } catch (Throwable $e) {
            throw $this->gatewayError($e);
        }

        return $this->settler->settle($payment, $this->aboutThis($payment, $result));
    }

    /**
     * Cancels a payment nobody finished. If the card was charged first, the
     * payment is confirmed instead. A provider error changes nothing.
     */
    public function cancel(Payment $payment): Payment
    {
        $gateway = $this->gatewayOf($payment);
        $provider = $this->provider($gateway);

        if (! $provider instanceof CancelsInPerson) {
            throw BillingException::because('cannot_cancel_in_person');
        }

        // A failed payment the provider could still charge must stay closable.
        $mayStillBeCharged = $payment->status === PaymentStatus::Failed
            && in_array($payment->failureReason(), FailureReason::mayStillSucceed(), true);

        if ($payment->status !== PaymentStatus::Pending && ! $mayStillBeCharged) {
            throw InvalidPaymentTransition::because('not_cancellable');
        }

        try {
            $result = $provider->cancelInPerson($gateway, $payment);
        } catch (Throwable $e) {
            throw $this->gatewayError($e);
        }

        $this->aboutThis($payment, $result);

        if (! $result->failed()) {
            return $this->settler->settle($payment, $result);
        }

        // A payment that already failed keeps its reason: only a pending one becomes cancelled.
        return $this->settler->abandon($payment, FailureReason::Cancelled)->refresh();
    }

    private function gatewayOf(Payment $payment): GatewayInstance
    {
        if (! $payment->isInPerson()) {
            throw GatewayNotOffered::because('not_in_person');
        }

        return $payment->gatewayInstance;
    }

    private function provider(GatewayInstance $gateway): ChargesInPerson
    {
        $provider = $gateway->gateway();

        if (! $provider instanceof ChargesInPerson) {
            throw GatewayNotOffered::because('not_in_person');
        }

        return $provider;
    }

    private function aboutThis(Payment $payment, ChargeResult $result): ChargeResult
    {
        if (! $this->settler->identifies($payment, $result)) {
            throw GatewayError::from('The provider answered about another payment.');
        }

        return $result;
    }

    private function gatewayError(Throwable $e): BillingException
    {
        return $e instanceof BillingException ? $e : GatewayError::from($e->getMessage(), $e);
    }
}
