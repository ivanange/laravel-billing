<?php

declare(strict_types=1);

namespace Ivanange\Billing\Console;

use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Ivanange\Billing\Billing;
use Ivanange\Billing\Enums\SubscriptionStatus;
use Ivanange\Billing\Events\CoverageExpiring;
use Ivanange\Billing\Events\CoverageLapsed;
use Ivanange\Billing\Models\Subscription;

/**
 * Daily: announce cover that is about to end and cover that just ended.
 * Each event fires once per paid_until value, so running the command twice
 * (or after a missed day) never sends duplicate reminders.
 */
class CheckCoverageCommand extends Command
{
    /** Lapses older than this are ignored, so a first run doesn't message everyone who ever lapsed. */
    private const LAPSE_LOOKBACK_DAYS = 7;

    protected $signature = 'billing:check-coverage {--date= : Pretend today is this date (Y-m-d)}';

    protected $description = 'Fire CoverageExpiring / CoverageLapsed events for subscriptions';

    public function handle(): int
    {
        $today = CarbonImmutable::parse($this->option('date') ?? 'today')->startOfDay();
        $daysBefore = max(0, (int) config('billing.reminders.days_before', 3));

        $expiring = $this->expiring($today, $daysBefore);
        $lapsed = $this->lapsed($today);

        $this->info("Expiring: {$expiring}, lapsed: {$lapsed}.");

        return self::SUCCESS;
    }

    private function expiring(CarbonImmutable $today, int $daysBefore): int
    {
        $last = $today->addDays($daysBefore);

        return $this->notify(
            $this->active()->where(fn (Builder $query) => $query
                ->where(fn (Builder $own) => $own->where('paid_until', '>=', $today)->where('paid_until', '<=', $last))
                ->orWhere(fn (Builder $switched) => $this->tookOver($switched)
                    ->where(fn (Builder $q) => $q->whereNull('paid_until')->orWhere('paid_until', '<=', $last)))),
            'expiry_notified_for',
            fn (CarbonImmutable $end): bool => $end->betweenIncluded($today, $last),
            CoverageExpiring::class,
        );
    }

    private function lapsed(CarbonImmutable $today): int
    {
        // Bounded window (grace up to a year) so old history isn't scanned daily.
        $oldest = $today->subDays(self::LAPSE_LOOKBACK_DAYS + 366);

        return $this->notify(
            $this->active()->where(fn (Builder $query) => $query
                ->where(fn (Builder $own) => $own->where('paid_until', '<', $today)->where('paid_until', '>=', $oldest))
                ->orWhere(fn (Builder $switched) => $this->tookOver($switched)
                    ->where(fn (Builder $q) => $q->whereNull('paid_until')->orWhere('paid_until', '<', $today)))),
            'lapse_notified_for',
            fn (CarbonImmutable $end, Subscription $subscription): bool => $end->lt($today)
                && (bool) $subscription->graceEndsOn()?->betweenIncluded($today->subDays(self::LAPSE_LOOKBACK_DAYS), $today->subDay()),
            CoverageLapsed::class,
        );
    }

    /** @return Builder<Subscription> */
    private function active(): Builder
    {
        return Billing::query('subscription')->with('plan')->where('status', SubscriptionStatus::Active->value);
    }

    /**
     * After a plan change the cover may still be the former plan's, so
     * paid_until alone does not tell when it ends.
     *
     * @param  Builder<Subscription>  $query
     * @return Builder<Subscription>
     */
    private function tookOver(Builder $query): Builder
    {
        return $query->whereNotNull('switched_from_id');
    }

    /**
     * @param  Builder<Subscription>  $subscriptions
     * @param  callable(CarbonImmutable, Subscription): bool  $due
     * @param  class-string  $event
     */
    private function notify(Builder $subscriptions, string $marker, callable $due, string $event): int
    {
        $count = 0;

        $subscriptions->chunkById(200, function ($chunk) use ($marker, $due, $event, &$count): void {
            foreach ($chunk as $subscription) {
                $end = $subscription->switched_from_id === null ? $subscription->paid_until : $subscription->coverEndsOn();

                if ($end === null || $subscription->getAttribute($marker)?->equalTo($end) || ! $due($end, $subscription)) {
                    continue;
                }

                $subscription->forceFill([$marker => $end])->save();
                event(new $event($subscription));
                $count++;
            }
        });

        return $count;
    }
}
