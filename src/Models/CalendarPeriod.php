<?php

declare(strict_types=1);

namespace Ivanange\Billing\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Ivanange\Billing\Billing;
use Ivanange\Billing\Database\Factories\CalendarPeriodFactory;

/**
 * @property string $label
 * @property CarbonImmutable $starts_on
 * @property CarbonImmutable $ends_on
 */
class CalendarPeriod extends Model
{
    /** @use HasFactory<CalendarPeriodFactory> */
    use HasFactory;

    protected $table = 'tally_calendar_periods';

    protected $fillable = ['calendar_id', 'label', 'starts_on', 'ends_on'];

    protected function casts(): array
    {
        return ['starts_on' => 'immutable_date', 'ends_on' => 'immutable_date'];
    }

    /**
     * @return BelongsTo<BillingCalendar, $this>
     */
    public function calendar(): BelongsTo
    {
        return $this->belongsTo(Billing::model('calendar'), 'calendar_id');
    }

    protected static function newFactory(): CalendarPeriodFactory
    {
        return CalendarPeriodFactory::new();
    }
}
