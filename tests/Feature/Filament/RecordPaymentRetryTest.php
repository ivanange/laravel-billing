<?php

declare(strict_types=1);

namespace Ivanange\Billing\Tests\Feature\Filament;

use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\Event;
use Ivanange\Billing\Events\PaymentRecorded;
use Ivanange\Billing\Models\Payment;
use Ivanange\Billing\Tests\FilamentTestCase;
use Ivanange\Billing\Tests\Fixtures\Filament\Pages\ListMembers;
use Ivanange\Billing\Tests\Support\Conflicts;
use Ivanange\Billing\Tests\Support\OnlineHelpers;
use Livewire\Livewire;

class RecordPaymentRetryTest extends FilamentTestCase
{
    use Conflicts;
    use OnlineHelpers;

    /** The form opens its own transaction around the recorder, so the form has to start again. */
    public function test_the_form_records_one_payment_after_a_conflict(): void
    {
        $member = $this->member();
        $price = $this->monthlyPrice();
        $cash = $this->gateway();
        Event::fake([PaymentRecorded::class]);
        $conflict = $this->conflictOn('tally_sequences', 2);

        Livewire::test(ListMembers::class)
            ->callAction(TestAction::make('recordPayment')->table($member), [
                'plan_id' => $price->plan_id,
                'price_id' => $price->id,
                'amount' => '15',
                'gateway_instance_id' => $cash->id,
                'method' => 'cash',
                'paid_on' => '2026-03-10',
            ])
            ->assertHasNoFormErrors();

        $this->assertSame(2, $conflict->seen);
        $this->assertSame('RCT-2026-000001', Payment::query()->sole()->receipt_number);
        Event::assertDispatchedTimes(PaymentRecorded::class, 1);
    }
}
