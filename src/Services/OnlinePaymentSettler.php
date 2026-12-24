<?php

declare(strict_types=1);

namespace Ivanange\Billing\Services;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Support\Facades\Log;
use Ivanange\Billing\Billing;
use Ivanange\Billing\Contracts\Billable;
use Ivanange\Billing\Data\ChargeResult;
use Ivanange\Billing\Data\PaymentDraft;
use Ivanange\Billing\Enums\ChargeStatus;
use Ivanange\Billing\Enums\DurationUnit;
use Ivanange\Billing\Enums\FailureReason;
use Ivanange\Billing\Enums\PaymentStatus;
use Ivanange\Billing\Events\PaymentAmountToCheck;
use Ivanange\Billing\Events\PaymentFailed;
use Ivanange\Billing\Models\Payment;
use Ivanange\Billing\Models\Plan;
use Ivanange\Billing\Models\Subscription;
use Ivanange\Billing\Periods\DurationTerm;
use Ivanange\Billing\Services\Concerns\DispatchesAfterCommit;
use Ivanange\Billing\Support\Transaction;

/**
 * Applies a provider's answer (verify call or webhook) to an online
 * payment, exactly once.
 *
 * The payment row is locked for the whole decision, so a callback and a
 * webhook arriving together, or a provider retrying a webhook, confirm the
 * payment once and create one set of cover. The provider's amount and
 * currency must equal the stored payment before any cover is given; a paid
 * answer with another amount waits for staff (see AmountChecker).
 */
class OnlinePaymentSettler
{
    use DispatchesAfterCommit;

    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly CoverageAllocator $allocator,
        private readonly PaymentConfirmer $confirmer,
    ) {}

    /**
     * @param  bool  $trusted  false for an unsigned call: it cannot open or end an amount check
     * @param  bool  $reopen  staff asked again about a payment that failed for its amount
     */
    public function settle(Payment $payment, ChargeResult $result, bool $trusted = true, bool $reopen = false): Payment
    {
        if (! $this->identifies($payment, $result)) {
            Log::warning('billing: result reference does not match payment', ['payment_id' => $payment->getKey()]);

            return $payment;
        }

        /** @var array{0: Payment, 1: ?string, 2: list<Subscription>} $outcome */
        $outcome = Transaction::run($this->db, function () use ($payment, $result, $trusted, $reopen): array {
            $locked = Billing::query('payment')->whereKey($payment->getKey())->lockForUpdate()->firstOrFail();

            return [$locked, ...$this->decide($locked, $result, $trusted, $reopen)];
        });

        [$locked, $event, $subscriptions] = $outcome;
        $payment->setRawAttributes($locked->getAttributes(), true);

        if ($event === 'confirmed') {
            $this->afterCommit(fn () => $this->confirmer->announce($payment, $subscriptions));
        } elseif ($event === 'failed') {
            $this->afterCommit(fn () => event(new PaymentFailed($payment)));
        } elseif ($event === 'amount_to_check') {
            $this->afterCommit(fn () => event(new PaymentAmountToCheck($payment)));
        }

        return $payment;
    }

    /** Whether a paid answer names another amount or currency than the payment, or none we can read. */
    public function amountDiffers(Payment $payment, ChargeResult $result): bool
    {
        return $result->succeeded()
            && ($result->amount !== $payment->amount || strtoupper((string) $result->currency) !== strtoupper($payment->currency));
    }

    /**
     * Confirms a payment whose received amount staff accepted. Call it inside
     * a transaction with the row locked, then announce the result after it.
     *
     * @return list<Subscription>
     */
    public function confirmAccepted(Payment $payment, ?Authenticatable $by): array
    {
        return $this->cover($payment, $by);
    }

    /**
     * Whether the provider's answer is about this payment: it must carry
     * our reference or the provider id stored for it.
     */
    public function identifies(Payment $payment, ChargeResult $result): bool
    {
        return in_array($result->reference, array_filter([$payment->reference, $payment->external_id]), true);
    }

    /**
     * Fail a payment the payer never completed. No-op unless still pending.
     *
     * @param  FailureReason  $reason  Unverifiable: the last check failed or did not name the
     *                                 payment, so it may have been paid; a later success still confirms it
     * @param  array<string, mixed>  $details
     */
    public function abandon(Payment $payment, FailureReason $reason = FailureReason::Abandoned, array $details = []): Payment
    {
        $failed = Transaction::run($this->db, function () use ($payment, $reason, $details): bool {
            $locked = Billing::query('payment')->whereKey($payment->getKey())->lockForUpdate()->firstOrFail();
            if ($locked->status !== PaymentStatus::Pending) {
                return false;
            }

            $this->fail($locked, $reason, $details);
            $payment->setRawAttributes($locked->getAttributes(), true);

            return true;
        });

        if ($failed) {
            $this->afterCommit(fn () => event(new PaymentFailed($payment)));
        }

        return $payment;
    }

    /**
     * @return array{0: ?string, 1: list<Subscription>} event to fire, subscriptions touched
     */
    private function decide(Payment $payment, ChargeResult $result, bool $trusted, bool $reopen): array
    {
        // Final states never change: duplicate webhooks and callback/webhook
        // races end here. A failed payment may still be confirmed by a later
        // verified success (the money was taken), never the other way round.
        $open = in_array($payment->status, [PaymentStatus::Pending, PaymentStatus::Failed, PaymentStatus::AmountToCheck], true);

        if (! $open || $result->status === ChargeStatus::Pending) {
            return [null, []];
        }

        $checking = $payment->status === PaymentStatus::AmountToCheck;

        // The provider already said this one was paid, so "failed" changes nothing.
        if ($checking && (! $trusted || $result->failed())) {
            return [null, []];
        }

        if ($result->failed()) {
            // Already failed: provider retries never fire PaymentFailed twice.
            if ($payment->status === PaymentStatus::Failed) {
                return [null, []];
            }

            $this->fail($payment, FailureReason::Declined, ['provider_message' => $result->message]);

            return ['failed', []];
        }

        if ($this->amountDiffers($payment, $result)) {
            // Payments that failed for their amount before this status existed only move when staff ask.
            $leave = $payment->failureReason() === FailureReason::AmountMismatch && ! $reopen;

            if (! $trusted || $leave) {
                return [null, []];
            }

            $this->openAmountCheck($payment, $result);

            return [$checking ? null : 'amount_to_check', []];
        }

        return ['confirmed', $this->confirm($payment, $result)];
    }

    private function openAmountCheck(Payment $payment, ChargeResult $result): void
    {
        $meta = (array) $payment->meta;
        $check = (array) ($meta['amount_check'] ?? []);
        $known = $result->amount !== null && $result->currency !== null;

        // A later answer we cannot read never replaces one we could.
        if (! $known && $check !== []) {
            return;
        }

        $this->afterCommit(fn () => Log::warning('billing: provider amount or currency differs from the payment', [
            'payment_id' => $payment->getKey(),
            'expected' => [$payment->amount, $payment->currency],
            'reported' => [$result->amount, $result->currency],
        ]));

        unset($meta['failure']);
        // The provider's own figure also replaces one typed by staff.
        $meta['amount_check'] = [
            'since' => $check['since'] ?? CarbonImmutable::now()->toIso8601String(),
            'reported' => ['amount' => $result->amount, 'currency' => $result->currency],
        ];

        $payment->forceFill([
            'status' => PaymentStatus::AmountToCheck,
            'external_id' => $payment->external_id ?? $result->externalId,
            'paid_on' => $check === [] ? CarbonImmutable::today() : $payment->paid_on,
            'recorded_by' => $this->recorderWithoutEntry($payment),
            'failed_at' => null,
            'failure_reason' => null,
            'meta' => $meta,
        ])->save();
    }

    /**
     * @return list<Subscription>
     */
    private function confirm(Payment $payment, ChargeResult $result): array
    {
        $payment->forceFill([
            // Keep the id stored at checkout: later lookups (webhooks, refunds) use it.
            'external_id' => $payment->external_id ?? $result->externalId,
            'paid_on' => $payment->status === PaymentStatus::AmountToCheck ? $payment->paid_on : CarbonImmutable::today(),
            'recorded_by' => $this->recorderWithoutEntry($payment),
            'failed_at' => null,
            'failure_reason' => null,
            'meta' => array_diff_key((array) $payment->meta, ['failure' => true, 'amount_check' => true]),
        ])->save();

        return $this->cover($payment, null);
    }

    /** Whoever typed an amount during a check no longer matters once the provider gives one. */
    private function recorderWithoutEntry(Payment $payment): int|string|null
    {
        return data_get($payment->meta, 'amount_check.entered') === null ? $payment->recorded_by : null;
    }

    /**
     * @return list<Subscription>
     */
    private function cover(Payment $payment, ?Authenticatable $by): array
    {
        $draft = $this->draft($payment);

        if ($draft === null) {
            // Money was taken but what it paid for is gone (deleted billable
            // or plan): confirm the payment, flag it for a person.
            $this->afterCommit(fn () => Log::warning('billing: confirmed online payment has nothing to cover', ['payment_id' => $payment->getKey()]));
            $payment->forceFill(['meta' => array_merge((array) $payment->meta, ['unallocated' => true])])->save();
        } else {
            $this->allocator->allocate($payment, $draft);
        }

        return $this->confirmer->apply($payment, $by);
    }

    private function draft(Payment $payment): ?PaymentDraft
    {
        $checkout = (array) data_get($payment->meta, 'checkout', []);
        $class = Relation::getMorphedModel((string) ($checkout['billable_type'] ?? '')) ?? (string) ($checkout['billable_type'] ?? '');

        $billable = is_a($class, Model::class, true) ? $this->findBillable($class, $checkout['billable_id'] ?? null) : null;
        $plan = Billing::query('plan')->withTrashed()->find($checkout['plan_id'] ?? null);
        $unit = DurationUnit::tryFrom((string) ($checkout['duration_unit'] ?? ''));

        if (! $billable instanceof Billable || $plan === null || $unit === null) {
            return null;
        }

        // The term was snapshotted at checkout: editing or deleting the price
        // afterwards never changes what an in-flight payment buys.
        return new PaymentDraft(
            billables: [$billable],
            plan: $plan,
            term: new DurationTerm($unit, max(1, (int) ($checkout['duration_count'] ?? 1))),
            gateway: $payment->gatewayInstance,
            method: $payment->method,
            amountPerBillable: $payment->amount,
            payer: $payment->payer,
        );
    }

    /**
     * @param  class-string<Model>  $class
     */
    private function findBillable(string $class, mixed $id): ?Model
    {
        $query = $class::query();

        if (in_array(SoftDeletes::class, class_uses_recursive($class), true)) {
            $query->withoutGlobalScope(SoftDeletingScope::class);
        }

        return is_scalar($id) ? $query->find($id) : null;
    }

    /**
     * @param  array<string, mixed>  $meta
     */
    private function fail(Payment $payment, FailureReason $reason, array $meta = []): void
    {
        $payment->forceFill([
            'status' => PaymentStatus::Failed,
            'failed_at' => CarbonImmutable::now(),
            'failure_reason' => $reason->value,
            'meta' => array_merge((array) $payment->meta, array_filter(['failure' => $meta ?: null])),
        ])->save();
    }
}
