<?php

declare(strict_types=1);

namespace Ivanange\Billing\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Ivanange\Billing\Billing;
use Ivanange\Billing\Contracts\ReceivesWebhooks;
use Ivanange\Billing\Contracts\SignsWebhooks;
use Ivanange\Billing\Data\ChargeResult;
use Ivanange\Billing\Enums\FailureReason;
use Ivanange\Billing\Enums\PaymentStatus;
use Ivanange\Billing\Events\WebhookHandled;
use Ivanange\Billing\Events\WebhookReceived;
use Ivanange\Billing\Exceptions\GatewayError;
use Ivanange\Billing\Exceptions\InvalidWebhook;
use Ivanange\Billing\Models\GatewayInstance;
use Ivanange\Billing\Models\Payment;
use Ivanange\Billing\Services\OnlinePaymentSettler;
use Ivanange\Billing\Services\ProviderStatus;
use Ivanange\Billing\Support\ModelKey;
use Throwable;

/**
 * POST /billing/webhooks/{instance}: one URL per gateway instance, so the
 * signature is checked with THAT instance's secret. Soft-deleted
 * instances still accept webhooks for their older payments.
 *
 * Responses: 404 unknown instance or no webhook support, 401 bad
 * signature, 200 otherwise (also for references we don't know, so the
 * provider stops retrying). Payloads and secrets are never logged.
 */
class WebhookController
{
    public function __invoke(Request $request, string $instance, OnlinePaymentSettler $settler): Response
    {
        $class = Billing::model('gateway_instance');
        $key = ModelKey::parse(new $class, $instance);
        $gateway = $key === null ? null : $class::query()->withTrashed()->find($key);
        abort_if($gateway === null, 404);

        try {
            $provider = $gateway->gateway();
        } catch (InvalidArgumentException) {
            abort(404);
        }

        abort_unless($provider instanceof ReceivesWebhooks, 404);

        try {
            $result = $provider->parseWebhook($gateway, $request);
        } catch (InvalidWebhook $e) {
            Log::warning('billing: webhook rejected', ['gateway_instance_id' => $gateway->id, 'reason' => $e->getMessage(), 'ip' => $request->ip()]);

            return response('', 401);
        }

        // Settle first: a failing listener must not hold up a payment.
        $payment = $result === null ? null : $this->settle($gateway, $result, $settler, $provider instanceof SignsWebhooks);

        WebhookReceived::dispatch($gateway, $this->payload($request), $provider instanceof SignsWebhooks);

        if ($payment !== null) {
            WebhookHandled::dispatch($gateway, $payment, $result);
        }

        return response('', 200);
    }

    private function settle(GatewayInstance $gateway, ChargeResult $result, OnlinePaymentSettler $settler, bool $signed): ?Payment
    {
        // Our own reference first; the provider's id (external_id, unique per
        // instance) only when no payment carries that reference.
        $scoped = Billing::query('payment')->where('gateway_instance_id', $gateway->id);
        $payment = (clone $scoped)->where('reference', $result->reference)->first()
            ?? (clone $scoped)->where('external_id', $result->reference)->first();

        if ($payment === null) {
            Log::info('billing: webhook for an unknown reference', ['gateway_instance_id' => $gateway->id]);

            return null;
        }

        $settler->settle($payment, $result, trusted: $signed);

        return $signed ? $payment : $this->askAboutAmount($payment, $result, $settler);
    }

    /**
     * An unsigned call cannot open an amount check. When it reports a wrong
     * amount for a payment still open, only the provider's own answer counts;
     * without one the reconcile command asks later.
     */
    private function askAboutAmount(Payment $payment, ChargeResult $result, OnlinePaymentSettler $settler): Payment
    {
        $open = $payment->status === PaymentStatus::Pending
            || ($payment->status === PaymentStatus::Failed && $payment->failureReason() !== FailureReason::AmountMismatch);

        if (! $open || ! $settler->identifies($payment, $result) || ! $settler->amountDiffers($payment, $result)) {
            return $payment;
        }

        try {
            $answer = app(ProviderStatus::class)->ask($payment);
        } catch (Throwable $e) {
            Log::warning('billing: could not check the amount of an unsigned webhook', [
                'payment_id' => $payment->getKey(),
                'provider_message' => $e instanceof GatewayError ? $e->providerMessage : $e::class,
            ]);

            return $payment;
        }

        return $answer === null ? $payment : $settler->settle($payment, $answer);
    }

    /** @return array<array-key, mixed> */
    private function payload(Request $request): array
    {
        $json = json_decode($request->getContent(), true);

        return is_array($json) ? $json : $request->request->all();
    }
}
