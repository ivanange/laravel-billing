<?php

declare(strict_types=1);

namespace Ivanange\Billing\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Ivanange\Billing\Billing;
use Ivanange\Billing\Database\Factories\CoveragePeriodFactory;
use Ivanange\Billing\Enums\PeriodStatus;

/**
 * Dates a billable is (or will be, once confirmed) covered for.
 *
 * @property int $id
 * @property CarbonImmutable $starts_on
 * @property CarbonImmutable $ends_on
 * @property CarbonImmutable $grace_ends_on
 * @property CarbonImmutable|null $original_ends_on the old end, only when "cancel now" cut this period
 * @property string|null $label
 * @property int $amount
 * @property string $currency
 * @property PeriodStatus $status
 */
class CoveragePeriod extends Model
{
    /** @use HasFactory<CoveragePeriodFactory> */
    use HasFactory;

    protected $table = 'tally_coverage_periods';

    protected $fillable = [
        'subscription_id', 'billable_type', 'billable_id', 'starts_on', 'ends_on',
        'grace_ends_on', 'label', 'amount', 'currency', 'status',
    ];

    protected function casts(): array
    {
        return [
            'starts_on' => 'immutable_date',
            'ends_on' => 'immutable_date',
            'grace_ends_on' => 'immutable_date',
            'original_ends_on' => 'immutable_date',
            'amount' => 'integer',
            'status' => PeriodStatus::class,
        ];
    }

    /**
     * @return BelongsTo<Subscription, $this>
     */
    public function subscription(): BelongsTo
    {
        return $this->belongsTo(Billing::model('subscription'), 'subscription_id');
    }

    /**
     * @return MorphTo<Model, $this>
     */
    public function billable(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * @return HasMany<PaymentAllocation, $this>
     */
    public function allocations(): HasMany
    {
        return $this->hasMany(Billing::model('payment_allocation'), 'coverage_period_id');
    }

    /**
     * @return BelongsToMany<Payment, $this>
     */
    public function payments(): BelongsToMany
    {
        return $this->belongsToMany(Billing::model('payment'), 'tally_payment_allocations', 'coverage_period_id', 'payment_id')->withPivot('amount')->withTimestamps();
    }

    protected static function newFactory(): CoveragePeriodFactory
    {
        return CoveragePeriodFactory::new();
    }
}
