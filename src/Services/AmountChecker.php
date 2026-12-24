<?php

declare(strict_types=1);

namespace Ivanange\Billing\Services;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Model;
use Ivanange\Billing\Billing;
use Ivanange\Billing\Contracts\Billable;
use Ivanange\Billing\Enums\FailureReason;
use Ivanange\Billing\Enums\PaymentStatus;
use Ivanange\Billing\Exceptions\BillingException;
use Ivanange\Billing\Exceptions\GatewayError;
use Ivanange\Billing\Exceptions\InvalidPaymentTransition;
use Ivanange\Billing\Models\Payment;
use Ivanange\Billing\Models\Plan;
use Ivanange\Billing\Models\Subscription;
use Ivanange\Billing\Services\Concerns\DispatchesAfterCommit;
use Ivanange\Billing\Support\Transaction;
use Throwable;

/**
 * Settles payments the provider reports as paid with an amount that differs
 * or cannot be read. To close one without cover, use PaymentVoider.
 */
class AmountChecker
{
    use DispatchesAfterCommit;

    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly Repository $config,
        private readonly OnlinePaymentSettler $settler,
        private readonly PaymentConfirmer $confirmer,
        private readonly ProviderStatus $provider,
    ) {}

    /**
     * Accepts the amount received and gives the cover.
     *
     * Pass the amount shown to the person: if the provider reported another
     * one meanwhile, it is refused.
     *
     * When the provider did not give a readable amount and currency, staff
     * pass the ones they see there. With the second-person rule on, that only
     * stores them: another person accepts by calling this with the same amount, or none.
     */
    public function accept(Payment $payment, ?Authenticatable $by, ?int $amount = null, ?string $currency = null): Payment
    {
        /** @var array{0: Payment, 1: list<Subscription>|null} $outcome */
        $outcome = Transaction::run($this->db, function () use ($payment, $by, $amount, $currency): array {
            $locked = Billing::query('payment')->whereKey($payment->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->status !== PaymentStatus::AmountToCheck) {
                throw InvalidPaymentTransition::because('amount_not_to_check');
            }

            if ($locked->reportedInAnotherCurrency()) {
                throw BillingException::because('amount_other_currency', ['currency' => $locked->currency]);
            }

            $secondPerson = (bool) $this->config->get('billing.confirmation.second_person', false);

            if ($secondPerson && $by === null) {
                throw BillingException::because('confirmer_required');
            }

            if ($locked->reportedAmount() === null && $amount !== null && ($amount !== $locked->receivedAmount() || ! $this->sameCurrency($locked, $currency))) {
                $this->enter($locked, $by, $amount, $currency);

                if ($secondPerson) {
                    return [$locked, null];
                }
            } elseif ($amount !== null && $amount !== $locked->receivedAmount()) {
                throw BillingException::because('amount_reported_by_provider');
            }

            $received = $locked->receivedAmount();

            if ($received === null || $received <= 0) {
                throw BillingException::because('amount_required');
            }

            if ($secondPerson && $locked->recorded_by !== null && (string) $by->getAuthIdentifier() === (string) $locked->recorded_by) {
                throw BillingException::because(data_get($locked->meta, 'amount_check.entered') === null ? 'self_confirmation' : 'self_accepted_amount');
            }

            $locked->forceFill(['expected_amount' => $locked->amount, 'amount' => $received]);

            return [$locked, $this->settler->confirmAccepted($locked, $by)];
        });

        [$locked, $subscriptions] = $outcome;
        $payment->setRawAttributes($locked->getAttributes(), true);

        if ($subscriptions !== null) {
            $this->afterCommit(fn () => $this->confirmer->announce($payment, $subscriptions));
        }

        return $payment;
    }

    /**
     * Asks the provider again about a payment that failed for its amount
     * before the "amount to check" status existed. Its answer confirms the
     * payment or opens the check; without a clear one nothing changes.
     */
    public function askAgain(Payment $payment): Payment
    {
        if (! self::canAskAgain($payment)) {
            throw InvalidPaymentTransition::because('amount_not_to_check');
        }

        try {
            $result = $this->provider->ask($payment);
        } catch (Throwable $e) {
            throw $e instanceof BillingException ? $e : GatewayError::from($e->getMessage(), $e);
        }

        return $result === null ? $payment : $this->settler->settle($payment, $result, reopen: true);
    }

    public static function canAskAgain(Payment $payment): bool
    {
        return $payment->status === PaymentStatus::Failed && $payment->failureReason() === FailureReason::AmountMismatch;
    }

    /** Whether this billable already paid for this plan and staff still check the amount. */
    public static function isChecking(Model&Billable $billable, Plan $plan): bool
    {
        // Few payments are ever in this state, and ids compare differently
        // inside JSON on each database: match them here.
        return Billing::query('payment')
            ->where('status', PaymentStatus::AmountToCheck->value)
            ->get(['id', 'meta'])
            ->contains(function (Payment $payment) use ($billable, $plan): bool {
                $checkout = (array) data_get($payment->meta, 'checkout', []);

                return ($checkout['billable_type'] ?? null) === $billable->getMorphClass()
                    && (string) ($checkout['billable_id'] ?? '') === (string) $billable->getKey()
                    && (string) ($checkout['plan_id'] ?? '') === (string) $plan->getKey();
            });
    }

    private function sameCurrency(Payment $payment, ?string $currency): bool
    {
        return $currency !== null && strtoupper($currency) === strtoupper($payment->currency);
    }

    private function enter(Payment $payment, ?Authenticatable $by, int $amount, ?string $currency): void
    {
        if (! $this->sameCurrency($payment, $currency)) {
            throw BillingException::because('amount_other_currency', ['currency' => $payment->currency]);
        }

        if ($amount <= 0) {
            throw BillingException::because('amount_required');
        }

        $meta = (array) $payment->meta;
        data_set($meta, 'amount_check.entered', $amount);
        $payment->forceFill(['meta' => $meta, 'recorded_by' => $by?->getAuthIdentifier()])->save();
    }
}
