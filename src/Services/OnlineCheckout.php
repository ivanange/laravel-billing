<?php

declare(strict_types=1);

namespace Ivanange\Billing\Services;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Str;
use Ivanange\Billing\Contracts\ChargesOnce;
use Ivanange\Billing\Contracts\NeedsRoutes;
use Ivanange\Billing\Data\CheckoutRequest;
use Ivanange\Billing\Data\PaymentIntent;
use Ivanange\Billing\Data\StartedCharge;
use Ivanange\Billing\Exceptions\BillingException;
use Ivanange\Billing\Exceptions\GatewayError;
use Ivanange\Billing\Exceptions\GatewayNotOffered;
use Ivanange\Billing\Gateways\Omnipay\OmnipayProvider;
use Ivanange\Billing\Models\Payment;
use Ivanange\Billing\Services\Concerns\StartsCheckouts;
use Ivanange\Billing\Support\Routes;
use Throwable;

/**
 * Starts a hosted online payment: stores a pending Payment (no cover yet)
 * and asks the provider for the checkout URL. Cover is created only when
 * the provider confirms (OnlinePaymentSettler), so an abandoned checkout
 * reserves nothing.
 */
class OnlineCheckout
{
    use StartsCheckouts;

    public function __construct(private readonly ConnectionInterface $db) {}

    public function start(CheckoutRequest $request): StartedCharge
    {
        $provider = $this->validate($request);

        if (AmountChecker::isChecking($request->billable, $request->plan)) {
            throw BillingException::because('amount_being_checked');
        }

        $payment = $this->createPending($request, 'plan_changed');

        try {
            $started = $provider->start($request->gateway, $this->intent($request, $payment));
        } catch (Throwable $e) {
            $this->markStartFailed($payment, $e);

            throw $e instanceof BillingException ? $e : GatewayError::from($e->getMessage(), $e);
        }

        if ($started->externalId !== null) {
            $payment->forceFill(['external_id' => $started->externalId])->save();
        }

        return $started;
    }

    private function validate(CheckoutRequest $request): ChargesOnce
    {
        $gateway = $request->gateway;
        $provider = $gateway->gateway();

        if (! $provider instanceof ChargesOnce) {
            throw GatewayNotOffered::because('not_online');
        }

        $this->assertSellable($request);
        Routes::assertExist(Routes::PAY_RETURN, ...($provider instanceof NeedsRoutes ? $provider::requiredRoutes() : []));

        $fields = $provider instanceof OmnipayProvider ? $provider::payerFields() : [];
        if (in_array('email', $fields, true) && filter_var($request->email, FILTER_VALIDATE_EMAIL) === false) {
            throw BillingException::because('email_required');
        }

        if (in_array('phone', $fields, true) && blank($request->phone)) {
            throw BillingException::because('phone_required');
        }

        return $provider;
    }

    private function intent(CheckoutRequest $request, Payment $payment): PaymentIntent
    {
        return new PaymentIntent(
            reference: (string) $payment->reference,
            amount: $payment->amount,
            currency: $payment->currency,
            method: $payment->method,
            returnUrl: route(Routes::PAY_RETURN, ['reference' => $payment->reference]),
            email: $request->email,
            phone: $request->phone,
            description: Str::limit($request->plan->name.' – '.$request->price->label, 100, ''),
            metadata: ['payment_id' => $payment->getKey()],
        );
    }
}
