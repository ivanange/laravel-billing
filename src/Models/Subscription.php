<?php

declare(strict_types=1);

namespace Ivanange\Billing\Models;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Ivanange\Billing\Billing;
use Ivanange\Billing\Database\Factories\SubscriptionFactory;
use Ivanange\Billing\Enums\PeriodStatus;
use Ivanange\Billing\Enums\SubscriptionStatus;
use Ivanange\Billing\Support\SubscriptionFamily;

/**
 * One billable on one plan. paid_until is a cached summary; the source of
 * truth is the paid coverage periods.
 *
 * @property int $id
 * @property SubscriptionStatus $status
 * @property CarbonImmutable|null $paid_until
 * @property CarbonImmutable|null $cancelled_at
 * @property string|null $cancel_reason
 * @property int|null $switched_from_id
 * @property CarbonImmutable|null $expiry_notified_for
 * @property CarbonImmutable|null $lapse_notified_for
 * @property Plan $plan
 * @property Model $billable
 */
class Subscription extends Model
{
    /** @use HasFactory<SubscriptionFactory> */
    use HasFactory;

    protected $table = 'tally_subscriptions';

    protected $fillable = ['plan_id', 'billable_type', 'billable_id', 'payer_type', 'payer_id', 'gateway_instance_id', 'status'];

    protected $attributes = ['status' => 'active'];

    protected function casts(): array
    {
        return [
            'status' => SubscriptionStatus::class,
            'paid_until' => 'immutable_date',
            'cancelled_at' => 'immutable_datetime',
            'expiry_notified_for' => 'immutable_date',
            'lapse_notified_for' => 'immutable_date',
        ];
    }

    /**
     * @return BelongsTo<Plan, $this>
     */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(Billing::model('plan'), 'plan_id')->withTrashed();
    }

    /**
     * @return MorphTo<Model, $this>
     */
    public function billable(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * @return MorphTo<Model, $this>
     */
    public function payer(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * @return BelongsTo<GatewayInstance, $this>
     */
    public function gatewayInstance(): BelongsTo
    {
        return $this->belongsTo(Billing::model('gateway_instance'), 'gateway_instance_id')->withTrashed();
    }

    /**
     * The subscription this one took over from when the plan changed.
     *
     * @return BelongsTo<Subscription, $this>
     */
    public function switchedFrom(): BelongsTo
    {
        return $this->belongsTo(Billing::model('subscription'), 'switched_from_id');
    }

    /**
     * @return HasMany<CoveragePeriod, $this>
     */
    public function coveragePeriods(): HasMany
    {
        return $this->hasMany(Billing::model('coverage_period'), 'subscription_id')->orderBy('starts_on');
    }

    /**
     * Last day of the latest period that reserves dates (paid or awaiting
     * confirmation), which is where the next period starts by default.
     */
    public function lastReservedDay(): ?CarbonImmutable
    {
        $last = $this->coveragePeriods()->getQuery()
            ->whereIn('status', PeriodStatus::occupying())
            ->max('ends_on');

        return $last === null ? null : CarbonImmutable::parse($last)->startOfDay();
    }

    /**
     * Last paid day, counting the plan this subscription took over from: just
     * after a plan change the new one has no cover of its own yet.
     */
    public function coverEndsOn(): ?CarbonImmutable
    {
        return $this->lastPaidPeriod()?->ends_on;
    }

    /** End of the grace days after coverEndsOn(). */
    public function graceEndsOn(): ?CarbonImmutable
    {
        return $this->lastPaidPeriod()?->grace_ends_on;
    }

    private function lastPaidPeriod(): ?CoveragePeriod
    {
        return SubscriptionFamily::around($this)->lastPeriod($this);
    }

    /** Paid days or grace after today, here or continued from a former plan: what "cancel now" would end. */
    public function hasCoverLeft(): bool
    {
        return Billing::query('coverage_period')
            ->whereIn('subscription_id', SubscriptionFamily::around($this)->continued($this)->modelKeys())
            ->where('status', PeriodStatus::Paid->value)
            ->where('grace_ends_on', '>', CarbonImmutable::today())
            ->exists();
    }

    /** Whether the customer left this plan for one that is still active. */
    public function isFormerPlan(): bool
    {
        return $this->status === SubscriptionStatus::Cancelled && SubscriptionFamily::around($this)->isFormerPlan($this);
    }

    /*
     * Questions, each with a scope of the same name. They are about this
     * subscription's own cover. The method runs the scope on this row, so the
     * two cannot disagree. The end of grace is stored on each period: no date
     * is computed in SQL.
     */

    public function active(): bool
    {
        return $this->answers('active');
    }

    public function cancelled(): bool
    {
        return $this->answers('cancelled');
    }

    /** Paid for that day, grace included. A cancelled subscription can still be covered. */
    public function covered(?DateTimeInterface $on = null): bool
    {
        return $this->answers('covered', $on);
    }

    /** Covered that day only thanks to the grace days. */
    public function onGracePeriod(?DateTimeInterface $on = null): bool
    {
        return $this->answers('onGracePeriod', $on);
    }

    /** Active, was paid for once, and nothing covers that day or a later one. */
    public function lapsed(?DateTimeInterface $on = null): bool
    {
        return $this->answers('lapsed', $on);
    }

    /** Cancelled, and nothing covers that day or a later one. */
    public function ended(?DateTimeInterface $on = null): bool
    {
        return $this->answers('ended', $on);
    }

    /** No confirmed payment gives it cover, now or in the past. */
    public function neverPaid(): bool
    {
        return $this->answers('neverPaid');
    }

    /** Active, and its paid days end within this many days (today counts). */
    public function expiringWithin(int $days): bool
    {
        return $this->answers('expiringWithin', $days);
    }

    private function answers(string $scope, mixed ...$arguments): bool
    {
        return $this->newQuery()->whereKey($this->getKey())->scopes([$scope => $arguments])->exists();
    }

    /** @param  Builder<static>  $query */
    public function scopeActive(Builder $query): void
    {
        $query->where('status', SubscriptionStatus::Active->value);
    }

    /** @param  Builder<static>  $query */
    public function scopeCancelled(Builder $query): void
    {
        $query->where('status', SubscriptionStatus::Cancelled->value);
    }

    /** @param  Builder<static>  $query */
    public function scopeCovered(Builder $query, ?DateTimeInterface $on = null): void
    {
        $day = self::day($on);
        $query->whereHas('coveragePeriods', fn (Builder $periods) => self::paid($periods)
            ->where('starts_on', '<=', $day)->where('grace_ends_on', '>=', $day));
    }

    /** @param  Builder<static>  $query */
    public function scopeOnGracePeriod(Builder $query, ?DateTimeInterface $on = null): void
    {
        $day = self::day($on);
        $this->scopeCovered($query, $on);
        $query->whereDoesntHave('coveragePeriods', fn (Builder $periods) => self::paid($periods)
            ->where('starts_on', '<=', $day)->where('ends_on', '>=', $day));
    }

    /** @param  Builder<static>  $query */
    public function scopeLapsed(Builder $query, ?DateTimeInterface $on = null): void
    {
        $this->scopeActive($query);
        $query->whereHas('coveragePeriods', fn (Builder $periods) => self::paid($periods));
        self::nothingLeft($query, $on);
    }

    /** @param  Builder<static>  $query */
    public function scopeEnded(Builder $query, ?DateTimeInterface $on = null): void
    {
        $this->scopeCancelled($query);
        self::nothingLeft($query, $on);
    }

    /** @param  Builder<static>  $query */
    public function scopeNeverPaid(Builder $query): void
    {
        $query->whereDoesntHave('coveragePeriods', fn (Builder $periods) => self::paid($periods));
    }

    /** @param  Builder<static>  $query */
    public function scopeExpiringWithin(Builder $query, int $days): void
    {
        $today = CarbonImmutable::today();
        $this->scopeActive($query);
        $query->where('paid_until', '>=', $today)->where('paid_until', '<=', $today->addDays($days));
    }

    /** @param  Builder<static>  $query */
    private static function nothingLeft(Builder $query, ?DateTimeInterface $on): void
    {
        $query->whereDoesntHave('coveragePeriods', fn (Builder $periods) => self::paid($periods)->where('grace_ends_on', '>=', self::day($on)));
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $periods
     * @return Builder<TModel>
     */
    private static function paid(Builder $periods): Builder
    {
        return $periods->where('status', PeriodStatus::Paid->value);
    }

    private static function day(?DateTimeInterface $on): CarbonImmutable
    {
        return CarbonImmutable::instance($on ?? now())->startOfDay();
    }

    protected static function newFactory(): SubscriptionFactory
    {
        return SubscriptionFactory::new();
    }
}
