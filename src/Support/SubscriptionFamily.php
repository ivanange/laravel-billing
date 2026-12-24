<?php

declare(strict_types=1);

namespace Ivanange\Billing\Support;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Ivanange\Billing\Billing;
use Ivanange\Billing\Contracts\Billable;
use Ivanange\Billing\Enums\PeriodStatus;
use Ivanange\Billing\Enums\SubscriptionStatus;
use Ivanange\Billing\Models\CoveragePeriod;
use Ivanange\Billing\Models\Plan;
use Ivanange\Billing\Models\Subscription;

/**
 * All the subscriptions of one billable, to follow its plan changes. There
 * are only a few, so the links are followed in memory, each one once: going
 * back to a former plan makes them point at each other.
 */
final readonly class SubscriptionFamily
{
    /** @param  Collection<int, Subscription>  $members */
    private function __construct(private Collection $members, private bool $locked) {}

    public static function of(Model&Billable $billable, bool $lock = false): self
    {
        return self::load($billable->getMorphClass(), $billable->getKey(), $lock);
    }

    /**
     * Locked in id order, whoever asks: two changes at once wait for each
     * other instead of blocking each other. Call it inside a transaction.
     */
    public static function around(Subscription $subscription, bool $lock = false): self
    {
        return self::load((string) $subscription->getAttribute('billable_type'), $subscription->getAttribute('billable_id'), $lock);
    }

    private static function load(string $type, mixed $id, bool $lock): self
    {
        return new self(
            Billing::query('subscription')
                ->where('billable_type', $type)
                ->where('billable_id', $id)
                ->orderBy('id')
                ->when($lock, fn ($query) => $query->lockForUpdate())
                ->get(),
            $lock,
        );
    }

    /** The row as it is now, which is what must be changed, not the caller's copy. */
    public function current(Subscription $subscription): Subscription
    {
        return $this->members->findOrFail($subscription->getKey());
    }

    public function onPlan(Plan $plan): ?Subscription
    {
        return $this->members->first(fn (Subscription $member): bool => (string) $member->getAttribute('plan_id') === (string) $plan->getKey());
    }

    /** Whether the customer left this plan for one that is still active, however many changes later. */
    public function isFormerPlan(Subscription $subscription): bool
    {
        if ($this->current($subscription)->status !== SubscriptionStatus::Cancelled) {
            return false;
        }

        return $this->follow($subscription, fn (Subscription $from, Subscription $to): bool => $this->linked($to, $from))
            ->contains(fn (Subscription $later): bool => $later->status === SubscriptionStatus::Active);
    }

    /**
     * The subscriptions this one took over from, nearest first.
     *
     * @return Collection<int, Subscription>
     */
    public function predecessors(Subscription $subscription): Collection
    {
        return $this->follow($subscription, fn (Subscription $from, Subscription $to): bool => $this->linked($from, $to));
    }

    /**
     * The subscriptions whose cover this one stands on: itself and the plans
     * it took over from. One that is active again stands on its own.
     *
     * @return Collection<int, Subscription>
     */
    public function continued(Subscription $subscription): Collection
    {
        return $this->predecessors($subscription)
            ->filter(fn (Subscription $earlier): bool => $earlier->status === SubscriptionStatus::Cancelled)
            ->prepend($this->current($subscription));
    }

    /**
     * The period that ends last, here or on a plan this one took over from.
     * After A → B → A that may be on B, so all are compared.
     *
     * @param  list<string>  $statuses
     */
    public function lastPeriod(Subscription $subscription, array $statuses = [PeriodStatus::Paid->value]): ?CoveragePeriod
    {
        return Billing::query('coverage_period')
            ->whereIn('subscription_id', [$subscription->getKey(), ...$this->predecessors($subscription)->modelKeys()])
            ->whereIn('status', $statuses)
            ->orderByDesc('ends_on')
            ->orderByDesc('grace_ends_on')
            ->when($this->locked, fn ($query) => $query->lockForUpdate())
            ->first();
    }

    private function linked(Subscription $newer, Subscription $older): bool
    {
        $from = $newer->getAttribute('switched_from_id');

        return $from !== null && (string) $from === (string) $older->getKey();
    }

    /**
     * @param  callable(Subscription, Subscription): bool  $leadsTo
     * @return Collection<int, Subscription>
     */
    private function follow(Subscription $start, callable $leadsTo): Collection
    {
        $found = new Collection;
        $next = [$this->current($start)];

        while (($from = array_shift($next)) !== null) {
            foreach ($this->members as $member) {
                if (! $member->is($start) && ! $found->contains($member) && $leadsTo($from, $member)) {
                    $found->push($member);
                    $next[] = $member;
                }
            }
        }

        return $found;
    }
}
