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
use Illuminate\Support\Carbon;
use Ivanange\Billing\Billing;
use Ivanange\Billing\Database\Factories\PaymentFactory;
use Ivanange\Billing\Enums\FailureReason;
use Ivanange\Billing\Enums\PaymentStatus;
use Ivanange\Billing\Support\BillableName;
use Ivanange\Billing\Support\Money;

/**
 * Money received (or claimed received) through one gateway instance and
 * method. Never deleted: wrong entries are voided with a reason.
 *
 * @property int $id
 * @property int $gateway_instance_id
 * @property string $method
 * @property int $amount the money received; until a payment is confirmed, the money asked for
 * @property int|null $expected_amount what was asked for, when staff accepted another amount
 * @property string $currency
 * @property PaymentStatus $status
 * @property CarbonImmutable $paid_on
 * @property string|null $reference
 * @property string|null $proof_path
 * @property int|string|null $recorded_by
 * @property int|string|null $confirmed_by
 * @property Carbon|null $created_at
 * @property string|null $external_id
 * @property string|null $failure_reason
 * @property CarbonImmutable|null $failed_at
 * @property CarbonImmutable|null $refunded_at
 * @property int|string|null $refunded_by
 * @property CarbonImmutable|null $refund_started_at
 * @property CarbonImmutable|null $refund_resolved_at
 * @property int|string|null $refund_resolved_by
 * @property 'refunded'|'not_refunded'|null $refund_resolution
 * @property string|null $receipt_number
 * @property CarbonImmutable|null $receipt_issued_at
 * @property array<string, mixed>|null $receipt what the receipt said when it was issued
 * @property CarbonImmutable|null $confirmed_at
 * @property array<string, mixed>|null $meta
 * @property GatewayInstance $gatewayInstance
 */
class Payment extends Model
{
    /** @use HasFactory<PaymentFactory> */
    use HasFactory;

    protected $table = 'tally_payments';

    protected $fillable = [
        'payer_type', 'payer_id', 'gateway_instance_id', 'method', 'amount', 'currency', 'status',
        'paid_on', 'reference', 'external_id', 'proof_path', 'notes', 'recorded_by', 'meta',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'expected_amount' => 'integer',
            'status' => PaymentStatus::class,
            'paid_on' => 'immutable_date',
            'confirmed_at' => 'immutable_datetime',
            'voided_at' => 'immutable_datetime',
            'failed_at' => 'immutable_datetime',
            'refunded_at' => 'immutable_datetime',
            'refund_started_at' => 'immutable_datetime',
            'refund_resolved_at' => 'immutable_datetime',
            'receipt_issued_at' => 'immutable_datetime',
            'receipt' => 'array',
            'meta' => 'array',
        ];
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
     * @return HasMany<PaymentAllocation, $this>
     */
    public function allocations(): HasMany
    {
        return $this->hasMany(Billing::model('payment_allocation'), 'payment_id');
    }

    /**
     * @return BelongsToMany<CoveragePeriod, $this>
     */
    public function coveragePeriods(): BelongsToMany
    {
        return $this->belongsToMany(Billing::model('coverage_period'), 'tally_payment_allocations', 'payment_id', 'coverage_period_id')->withPivot('amount')->withTimestamps();
    }

    /**
     * @return BelongsTo<Model, $this>
     */
    public function recorder(): BelongsTo
    {
        return $this->belongsTo(self::userModel(), 'recorded_by');
    }

    /**
     * @return BelongsTo<Model, $this>
     */
    public function confirmer(): BelongsTo
    {
        return $this->belongsTo(self::userModel(), 'confirmed_by');
    }

    /**
     * @return BelongsTo<Model, $this>
     */
    public function voider(): BelongsTo
    {
        return $this->belongsTo(self::userModel(), 'voided_by');
    }

    /**
     * Names of everyone this payment covers.
     *
     * @return list<string>
     */
    public function beneficiaryNames(): array
    {
        return $this->coveragePeriods
            ->map(fn (CoveragePeriod $period): string => BillableName::of($period->billable))
            ->unique()
            ->values()
            ->all();
    }

    /**
     * @return class-string<Model>
     */
    private static function userModel(): string
    {
        return (string) config('billing.user_model', config('auth.providers.users.model'));
    }

    /**
     * @return BelongsTo<Model, $this>
     */
    public function refunder(): BelongsTo
    {
        return $this->belongsTo(self::userModel(), 'refunded_by');
    }

    /**
     * Who settled a stuck refund by hand.
     *
     * @return BelongsTo<Model, $this>
     */
    public function refundResolver(): BelongsTo
    {
        return $this->belongsTo(self::userModel(), 'refund_resolved_by');
    }

    /** The amount the provider reported during an amount check; null when it gave none we can read. */
    public function reportedAmount(): ?int
    {
        $reported = (array) data_get($this->meta, 'amount_check.reported', []);

        return isset($reported['amount'], $reported['currency']) ? (int) $reported['amount'] : null;
    }

    public function reportedInAnotherCurrency(): bool
    {
        $currency = data_get($this->meta, 'amount_check.reported.currency');

        return is_string($currency) && strtoupper($currency) !== strtoupper($this->currency);
    }

    /** The amount staff can accept: the provider's, or the one a person typed from its dashboard. */
    public function receivedAmount(): ?int
    {
        $entered = data_get($this->meta, 'amount_check.entered');

        return $this->reportedAmount() ?? (is_int($entered) ? $entered : null);
    }

    /**
     * The failure reason, or null when none is stored or the stored value is
     * not one this version knows (it is kept as written, never rejected).
     */
    public function failureReason(): ?FailureReason
    {
        return is_string($this->failure_reason) ? FailureReason::tryFrom($this->failure_reason) : null;
    }

    public function isOnline(): bool
    {
        return data_get($this->meta, 'checkout') !== null && ! $this->isInPerson();
    }

    /** Taken on a card reader or a phone, through InPersonCheckout. */
    public function isInPerson(): bool
    {
        return data_get($this->meta, 'channel') === 'in_person';
    }

    public function formattedAmount(): string
    {
        return Money::format($this->amount, $this->currency);
    }

    public function methodLabel(): string
    {
        return $this->gatewayInstance->methodLabel($this->method);
    }

    protected static function newFactory(): PaymentFactory
    {
        return PaymentFactory::new();
    }
}
