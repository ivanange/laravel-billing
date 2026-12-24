<?php

declare(strict_types=1);

namespace Ivanange\Billing\Services;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Ivanange\Billing\Billing;
use Ivanange\Billing\Contracts\Billable;
use Ivanange\Billing\Enums\PeriodStatus;
use Ivanange\Billing\Enums\SubscriptionStatus;
use Ivanange\Billing\Events\SubscriptionCancelled;
use Ivanange\Billing\Events\SubscriptionResumed;
use Ivanange\Billing\Events\SubscriptionSwitched;
use Ivanange\Billing\Exceptions\BillingException;
use Ivanange\Billing\Exceptions\SubscriptionNotResumable;
use Ivanange\Billing\Models\Plan;
use Ivanange\Billing\Models\Subscription;
use Ivanange\Billing\Services\Concerns\DispatchesAfterCommit;
use Ivanange\Billing\Support\SubscriptionFamily;
use Ivanange\Billing\Support\Transaction;

/**
 * Stops, resumes and changes subscriptions. Payments are never touched:
 * sending money back is a separate decision (PaymentRefunder).
 */
class SubscriptionManager
{
    use DispatchesAfterCommit;

    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly CoverageLedger $ledger,
    ) {}

    /** Stops reminders. The cover already paid for runs to its end. */
    public function cancel(Subscription $subscription, ?string $reason = null, ?Authenticatable $by = null): Subscription
    {
        return $this->stop($subscription, $reason, $by, now: false);
    }

    /**
     * Stops reminders and ends the cover today, grace days included, also
     * when it was paid on a former plan and continued here. Also
     * for a subscription already cancelled whose cover is still running.
     */
    public function cancelNow(Subscription $subscription, ?string $reason = null, ?Authenticatable $by = null): Subscription
    {
        return $this->stop($subscription, $reason, $by, now: true);
    }

    /** Cover cut by cancelNow() is not restored. */
    public function resume(Subscription $subscription): Subscription
    {
        Transaction::run($this->db, function () use ($subscription): void {
            $family = SubscriptionFamily::around($subscription, lock: true);
            $current = $family->current($subscription);

            if ($current->status !== SubscriptionStatus::Cancelled) {
                throw SubscriptionNotResumable::because('subscription_not_cancelled');
            }

            if ($family->isFormerPlan($current)) {
                throw SubscriptionNotResumable::because('former_plan');
            }

            $this->reactivate($current, $family);
            $this->copy($current, $subscription);
        });

        $this->afterCommit(fn () => event(new SubscriptionResumed($subscription)));

        return $subscription;
    }

    /**
     * Moves the customer to another plan. Cover on the new one starts where
     * the old one ends, or tomorrow when $now ends the old cover today.
     *
     * @return Subscription the subscription on the new plan
     */
    public function changePlan(Subscription $subscription, Plan $to, bool $now = false, ?string $reason = null, ?Authenticatable $by = null): Subscription
    {
        [$new, $unused] = Transaction::run($this->db, function () use ($subscription, $to, $now, $reason, $by): array {
            $family = SubscriptionFamily::around($subscription, lock: true);
            $old = $family->current($subscription);
            $this->guardChange($old, $to, $family->onPlan($to));

            $new = Billing::query('subscription')->createOrFirst(
                [
                    'plan_id' => $to->getKey(),
                    'billable_type' => $old->getAttribute('billable_type'),
                    'billable_id' => $old->getAttribute('billable_id'),
                ],
                ['gateway_instance_id' => $old->getAttribute('gateway_instance_id')],
            );

            // Someone paid for the new plan since we looked.
            if (! $new->wasRecentlyCreated && $family->onPlan($to) === null) {
                throw BillingException::because('already_on_plan');
            }

            // What was paid on the plan they go back to stays theirs.
            $unused = $now ? $this->endCover($family->continued($old)->reject(fn (Subscription $s): bool => $s->is($new))) : null;
            $this->markCancelled($old, $reason, $by);
            $new->forceFill([
                ...$this->activeAgain(),
                'payer_type' => $old->getAttribute('payer_type'),
                'payer_id' => $old->getAttribute('payer_id'),
                'switched_from_id' => $old->getKey(),
            ])->save();
            $this->copy($old, $subscription);

            return [$new, $unused];
        });

        $this->afterCommit(fn () => event(new SubscriptionSwitched($subscription, $new, $unused)));

        return $new;
    }

    /**
     * For a payment being confirmed, inside its transaction: a customer who
     * pays after cancelling wants to continue. One who paid before does not
     * undo the cancellation.
     */
    public function resumeForPayment(Subscription $current, SubscriptionFamily $family, CarbonImmutable $paymentCreatedAt): void
    {
        $cancelledAt = $current->cancelled_at;

        if ($current->status !== SubscriptionStatus::Cancelled
            || ($cancelledAt !== null && $paymentCreatedAt->lt($cancelledAt))
            || $family->isFormerPlan($current)) {
            return;
        }

        $this->reactivate($current, $family);
        $this->afterCommit(fn () => event(new SubscriptionResumed($current)));
    }

    private function stop(Subscription $subscription, ?string $reason, ?Authenticatable $by, bool $now): Subscription
    {
        Transaction::run($this->db, function () use ($subscription, $reason, $by, $now): void {
            $family = SubscriptionFamily::around($subscription, lock: true);
            $current = $family->current($subscription);

            if ($current->status === SubscriptionStatus::Cancelled && ! ($now && $current->hasCoverLeft())) {
                throw BillingException::because('already_cancelled');
            }

            if ($now) {
                $this->endCover($family->continued($current));
            }

            $this->markCancelled($current, $reason, $by);
            $this->copy($current, $subscription);
        });

        $this->afterCommit(fn () => event(new SubscriptionCancelled($subscription, $now)));

        return $subscription;
    }

    private function guardChange(Subscription $old, Plan $to, ?Subscription $existing): void
    {
        $billable = $old->billable;

        match (true) {
            $old->status !== SubscriptionStatus::Active => throw BillingException::because('resume_before_change'),
            (string) $old->getAttribute('plan_id') === (string) $to->getKey() => throw BillingException::because('same_plan'),
            ! $to->is_active || $to->trashed() => throw BillingException::because('plan_inactive'),
            ! $billable instanceof Billable => throw BillingException::because('not_billable'),
            ! $to->accepts($billable) => throw BillingException::because('plan_does_not_accept', ['billable' => $billable->billingName()]),
            $to->currency !== $old->plan->currency => throw BillingException::because('plan_other_currency'),
            $existing?->status === SubscriptionStatus::Active => throw BillingException::because('already_on_plan'),
            default => null,
        };
    }

    /**
     * Today becomes the last covered day.
     *
     * @param  Collection<int, Subscription>  $subscriptions
     * @return int what was paid for the days cut, in minor units
     */
    private function endCover(Collection $subscriptions): int
    {
        $today = CarbonImmutable::today();
        $unused = 0;

        $periods = Billing::query('coverage_period')
            ->whereIn('subscription_id', $subscriptions->modelKeys())
            ->where('status', PeriodStatus::Paid->value)
            ->where('grace_ends_on', '>', $today)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        foreach ($periods as $period) {
            if ($period->starts_on->gt($today)) {
                $period->forceFill(['status' => PeriodStatus::Void])->save();
                $unused += $period->amount;

                continue;
            }

            if ($period->ends_on->gt($today)) {
                $days = (int) $period->starts_on->diffInDays($period->ends_on) + 1;
                $left = (int) $today->diffInDays($period->ends_on);
                // Rounded down, and split so a large amount cannot overflow.
                $unused += intdiv($period->amount, $days) * $left + intdiv(($period->amount % $days) * $left, $days);
            }

            $period->forceFill([
                // Filled even when only the grace is cut: it marks the period as cut.
                'original_ends_on' => $period->ends_on,
                'ends_on' => $period->ends_on->min($today),
                'grace_ends_on' => $today,
            ])->save();
        }

        $subscriptions->each(fn (Subscription $subscription) => $this->ledger->refresh($subscription));

        return $unused;
    }

    private function markCancelled(Subscription $subscription, ?string $reason, ?Authenticatable $by): void
    {
        $reason = trim((string) $reason);

        $subscription->forceFill([
            'status' => SubscriptionStatus::Cancelled,
            'cancelled_at' => CarbonImmutable::now(),
            'cancelled_by' => $by?->getAuthIdentifier(),
            'cancel_reason' => $reason === '' ? null : $reason,
        ])->save();
    }

    private function reactivate(Subscription $subscription, SubscriptionFamily $family): void
    {
        $subscription->forceFill($this->activeAgain());

        // The plan it took over from was taken up again meanwhile: from now on they stand side by side.
        if ($family->predecessors($subscription)->contains(fn (Subscription $earlier): bool => $earlier->status === SubscriptionStatus::Active)) {
            $subscription->forceFill(['switched_from_id' => null]);
        }

        $subscription->save();
    }

    /** @return array<string, mixed> */
    private function activeAgain(): array
    {
        return ['status' => SubscriptionStatus::Active, 'cancelled_at' => null, 'cancelled_by' => null, 'cancel_reason' => null];
    }

    /** The caller's object shows what was stored. */
    private function copy(Subscription $from, Model $to): void
    {
        $to->setRawAttributes($from->getAttributes(), true);
    }
}
