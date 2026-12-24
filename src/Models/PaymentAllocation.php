<?php

declare(strict_types=1);

namespace Ivanange\Billing\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Ivanange\Billing\Billing;
use Ivanange\Billing\Database\Factories\PaymentAllocationFactory;

/**
 * The share of a payment that pays for one coverage period. One payment can
 * pay many periods (several months, or a whole group of billables).
 */
class PaymentAllocation extends Model
{
    /** @use HasFactory<PaymentAllocationFactory> */
    use HasFactory;

    protected $table = 'tally_payment_allocations';

    protected $fillable = ['payment_id', 'coverage_period_id', 'amount'];

    protected function casts(): array
    {
        return ['amount' => 'integer'];
    }

    /**
     * @return BelongsTo<Payment, $this>
     */
    public function payment(): BelongsTo
    {
        return $this->belongsTo(Billing::model('payment'), 'payment_id');
    }

    /**
     * @return BelongsTo<CoveragePeriod, $this>
     */
    public function coveragePeriod(): BelongsTo
    {
        return $this->belongsTo(Billing::model('coverage_period'), 'coverage_period_id');
    }

    protected static function newFactory(): PaymentAllocationFactory
    {
        return PaymentAllocationFactory::new();
    }
}
