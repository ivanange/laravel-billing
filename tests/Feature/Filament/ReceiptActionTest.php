<?php

declare(strict_types=1);

namespace Ivanange\Billing\Tests\Feature\Filament;

use Illuminate\Support\Facades\Gate;
use Ivanange\Billing\Filament\Resources\Payments\Pages\ViewPayment;
use Ivanange\Billing\Models\Payment;
use Ivanange\Billing\Tests\FilamentTestCase;
use Livewire\Livewire;

class ReceiptActionTest extends FilamentTestCase
{
    public function test_staff_get_a_short_link_and_the_payers_link(): void
    {
        $payment = $this->record();

        $page = Livewire::test(ViewPayment::class, ['record' => $payment->id])
            ->assertSee('RCT-2026-000001')
            ->mountAction('receipt')
            ->assertActionMounted('receipt');
        $window = $page->instance()->getMountedAction()->getModalContent()->toHtml();

        foreach (['Open the receipt', 'Download PDF', 'until April 9, 2026', 'expires='.now()->addMinutes(5)->getTimestamp(), 'expires='.now()->addDays(30)->getTimestamp()] as $text) {
            $this->assertStringContainsString($text, $window);
        }
    }

    public function test_no_receipt_or_no_right_no_action(): void
    {
        config(['billing.confirmation.second_person' => true]);
        $waiting = $this->record();
        Livewire::test(ViewPayment::class, ['record' => $waiting->id])->assertActionHidden('receipt');

        config(['billing.confirmation.second_person' => false]);
        $payment = $this->record();
        // The screen is allowed, this payment's receipt is not.
        Gate::define('billing.view', fn ($user, ?Payment $record = null): bool => $record === null);
        Livewire::test(ViewPayment::class, ['record' => $payment->id])->assertActionHidden('receipt');
    }
}
