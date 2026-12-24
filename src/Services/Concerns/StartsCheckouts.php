<?php

declare(strict_types=1);

namespace Ivanange\Billing\Services\Concerns;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Ivanange\Billing\Billing;
use Ivanange\Billing\Data\CheckoutRequest;
use Ivanange\Billing\Enums\FailureReason;
use Ivanange\Billing\Enums\PaymentStatus;
use Ivanange\Billing\Events\PaymentFailed;
use Ivanange\Billing\Exceptions\BillingException;
use Ivanange\Billing\Exceptions\GatewayError;
use Ivanange\Billing\Exceptions\GatewayNotOffered;
use Ivanange\Billing\Models\Payment;
use Ivanange\Billing\Support\SubscriptionFamily;
use Ivanange\Billing\Support\Transaction;
use Throwable;

/** What online and in-person checkout have in common. */
trait StartsCheckouts
{
    use DispatchesAfterCommit;

    /** @throws BillingException when this gateway cannot sell this price */
    private function assertSellable(CheckoutRequest $request): void
    {
        $gateway = $request->gateway;

        match (true) {
            ! $gateway->is_active || $gateway->trashed() => throw GatewayNotOffered::because('gateway_inactive'),
            ! $gateway->offersMethod($request->method) => throw GatewayNotOffered::because('method_not_offered'),
            ! $gateway->supportsCurrency($request->plan->currency) => throw GatewayNotOffered::because('currency_not_supported', ['currency' => $request->plan->currency]),
            ! $request->plan->is_active || $request->plan->trashed() => throw BillingException::because('plan_inactive'),
            ! $request->plan->accepts($request->billable) => throw BillingException::because('plan_does_not_accept', ['billable' => $request->billable->billingName()]),
            (int) $request->price->plan_id !== (int) $request->plan->getKey() => throw BillingException::because('price_not_in_plan'),
            $request->price->isCalendar() => throw BillingException::because('calendar_price_offline_only'),
            (int) $request->price->amount <= 0 => throw BillingException::because('amount_required'),
            default => null,
        };
    }

    /** @param  array<string, mixed>  $meta  added to what the checkout records */
    private function createPending(CheckoutRequest $request, string $formerPlanError, array $meta = []): Payment
    {
        return Transaction::run($this->db, function () use ($request, $formerPlanError, $meta): Payment {
            // Locked: a plan change at this moment comes either before, and
            // refuses this checkout, or after a payment that already exists.
            $family = SubscriptionFamily::of($request->billable, lock: true);
            $subscription = $family->onPlan($request->plan);

            if ($subscription !== null && $family->isFormerPlan($subscription)) {
                throw BillingException::because($formerPlanError);
            }

            return $this->insertPending($request, $meta);
        });
    }

    /** @param  array<string, mixed>  $meta */
    private function insertPending(CheckoutRequest $request, array $meta): Payment
    {
        $payer = $request->payer ?? $request->billable;

        return Billing::query('payment')->create([
            'payer_type' => $payer->getMorphClass(),
            'payer_id' => $payer->getKey(),
            'gateway_instance_id' => $request->gateway->getKey(),
            'method' => $request->method,
            'amount' => (int) $request->price->amount,
            'currency' => $request->plan->currency,
            'status' => PaymentStatus::Pending,
            'paid_on' => CarbonImmutable::today(),
            'reference' => 'BIL-'.Str::upper((string) Str::ulid()),
            'meta' => [...$meta, 'checkout' => [
                'billable_type' => $request->billable->getMorphClass(),
                'billable_id' => $request->billable->getKey(),
                'plan_id' => $request->plan->getKey(),
                'plan_price_id' => $request->price->getKey(),
                // Snapshot: what this payment buys, fixed at checkout.
                'duration_unit' => $request->price->duration_unit?->value,
                'duration_count' => (int) $request->price->duration_count,
                'price_label' => $request->price->label,
            ]],
        ]);
    }

    private function markStartFailed(Payment $payment, Throwable $e): void
    {
        $payment->forceFill([
            'status' => PaymentStatus::Failed,
            'failed_at' => CarbonImmutable::now(),
            'failure_reason' => FailureReason::StartFailed->value,
        ])->save();

        Log::warning('billing: checkout could not be started', [
            'payment_id' => $payment->getKey(),
            'gateway_instance_id' => $payment->gateway_instance_id,
            'provider_message' => $e instanceof GatewayError ? $e->providerMessage : $e::class,
        ]);

        $this->afterCommit(fn () => event(new PaymentFailed($payment)));
    }
}
