<?php

declare(strict_types=1);

namespace Ivanange\Billing\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Ivanange\Billing\Billing;
use Ivanange\Billing\Database\Factories\BillingCalendarFactory;

/**
 * Named fixed periods, e.g. school terms or farming seasons.
 */
class BillingCalendar extends Model
{
    /** @use HasFactory<BillingCalendarFactory> */
    use HasFactory;

    protected $table = 'tally_calendars';

    protected $fillable = ['name'];

    /**
     * @return HasMany<CalendarPeriod, $this>
     */
    public function periods(): HasMany
    {
        return $this->hasMany(Billing::model('calendar_period'), 'calendar_id')->orderBy('starts_on');
    }

    protected static function newFactory(): BillingCalendarFactory
    {
        return BillingCalendarFactory::new();
    }
}
