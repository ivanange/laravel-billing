<?php

declare(strict_types=1);

namespace Ivanange\Billing\Tests\Unit;

use Ivanange\Billing\Models\Payment;
use Ivanange\Billing\Tests\TestCase;

class PaymentChannelTest extends TestCase
{
    public function test_a_payment_is_online_in_person_or_neither(): void
    {
        $online = new Payment(['meta' => ['checkout' => ['plan_id' => 1]]]);
        $inPerson = new Payment(['meta' => ['channel' => 'in_person', 'checkout' => ['plan_id' => 1]]]);
        $offline = new Payment;

        $this->assertSame([true, false], [$online->isOnline(), $online->isInPerson()]);
        $this->assertSame([false, true], [$inPerson->isOnline(), $inPerson->isInPerson()]);
        $this->assertSame([false, false], [$offline->isOnline(), $offline->isInPerson()]);
    }
}
