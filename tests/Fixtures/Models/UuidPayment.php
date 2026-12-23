<?php

declare(strict_types=1);

namespace Ivanange\Billing\Tests\Fixtures\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Ivanange\Billing\Models\Payment;

/** UUID keys with Laravel's own trait. */
class UuidPayment extends Payment
{
    use HasUuids;

    protected $table = 'uuid_payments';
}
