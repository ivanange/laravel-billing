<?php

declare(strict_types=1);

namespace Ivanange\Billing\Tests\Fixtures\Models;

use Ivanange\Billing\Models\Payment;

/** UUID keys without Laravel's HasUuids, which would check route values itself. */
class PlainUuidPayment extends Payment
{
    protected $table = 'uuid_payments';

    protected $keyType = 'string';

    public $incrementing = false;
}
