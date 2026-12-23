<?php

declare(strict_types=1);

namespace Ivanange\Billing\Tests\Feature\Filament;

use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Ivanange\Billing\Data\ChargeResult;
use Ivanange\Billing\Enums\ChargeStatus;
use Ivanange\Billing\Enums\FailureReason;
use Ivanange\Billing\Enums\PaymentStatus;
use Ivanange\Billing\Filament\Resources\Payments\Pages\ListPayments;
use Ivanange\Billing\Filament\Resources\Payments\Pages\ViewPayment;
use Ivanange\Billing\Filament\Resources\Payments\PaymentResource;
use Ivanange\Billing\Models\Payment;
use Ivanange\Billing\Services\OnlinePaymentSettler;
use Ivanange\Billing\Support\Money;
use Ivanange\Billing\Tests\FilamentTestCase;
use Ivanange\Billing\Tests\Support\OnlineHelpers;
use Livewire\Livewire;

class AmountCheckActionsTest extends FilamentTestCase
{
    use OnlineHelpers;

    private function toCheck(?int $amount = 1400, string $currency = 'GHS'): Payment
    {
        $payment = $this->startCheckout();

        return app(OnlinePaymentSettler::class)->settle($payment, new ChargeResult(ChargeStatus::Succeeded, (string) $payment->reference, $amount, $currency, 'x'));
    }

    public function test_staff_are_alerted_and_see_both_amounts(): void
    {
        $payment = $this->toCheck();

        $this->assertSame('1', PaymentResource::getNavigationBadge());
        $this->assertSame('danger', PaymentResource::getNavigationBadgeColor());
        Livewire::test(ViewPayment::class, ['record' => $payment->id])
            ->assertSee('Paid, amount to check')
            ->assertSee(Money::format(1500, 'GHS'))
            ->assertSee(Money::format(1400, 'GHS'));
    }

    public function test_a_reported_amount_is_accepted_without_typing(): void
    {
        $payment = $this->toCheck();

        Livewire::test(ListPayments::class)->callAction(TestAction::make('acceptAmount')->table($payment))->assertHasNoFormErrors();

        $payment->refresh();
        $this->assertSame([PaymentStatus::Confirmed, 1400, 1500], [$payment->status, $payment->amount, $payment->expected_amount]);
        $this->assertNull(PaymentResource::getNavigationBadge());
        Livewire::test(ViewPayment::class, ['record' => $payment->id])->assertSee('Expected amount')->assertSee(Money::format(1500, 'GHS'));
    }

    public function test_an_amount_the_provider_corrects_meanwhile_is_not_accepted_unseen(): void
    {
        $payment = $this->toCheck(1400);
        $page = Livewire::test(ViewPayment::class, ['record' => $payment->id])->mountAction('acceptAmount');

        $this->reportAgain($payment, 200);
        $page->callMountedAction()->assertNotified('The provider reports another amount. Check the amount shown now, then try again.');
        $this->assertSame([PaymentStatus::AmountToCheck, 1500], [$payment->refresh()->status, $payment->amount]);

        // The window closed. Opened again, it shows the new amount, which can be accepted.
        $page->assertActionNotMounted()->callAction('acceptAmount');
        $this->assertSame([PaymentStatus::Confirmed, 200], [$payment->refresh()->status, $payment->amount]);
    }

    public function test_a_typed_amount_is_refused_when_the_provider_gives_its_own_meanwhile(): void
    {
        $payment = $this->toCheck(null);
        $page = Livewire::test(ViewPayment::class, ['record' => $payment->id])
            ->mountAction('acceptAmount')->setActionData(['amount' => '14.50', 'currency' => 'same']);

        $this->reportAgain($payment, 200);
        $page->callMountedAction();

        $this->assertSame([PaymentStatus::AmountToCheck, 200], [$payment->refresh()->status, $payment->reportedAmount()]);
    }

    private function reportAgain(Payment $payment, int $amount): void
    {
        app(OnlinePaymentSettler::class)->settle(
            Payment::query()->findOrFail($payment->id),
            new ChargeResult(ChargeStatus::Succeeded, (string) $payment->reference, $amount, 'GHS', 'x'),
        );
    }

    public function test_an_unreadable_amount_is_typed_and_another_currency_is_refused(): void
    {
        $payment = $this->toCheck(null);
        $page = fn () => Livewire::test(ViewPayment::class, ['record' => $payment->id])->assertSee('Could not be read');

        $page()->callAction('acceptAmount', ['amount' => '14,50', 'currency' => 'other'])->assertHasFormErrors(['currency']);
        $page()->callAction('acceptAmount', ['amount' => '1,450', 'currency' => 'same'])->assertHasFormErrors(['amount']);
        $page()->callAction('acceptAmount', ['amount' => '', 'currency' => 'same'])->assertHasFormErrors(['amount']);
        $this->assertSame(PaymentStatus::AmountToCheck, $payment->refresh()->status);

        Livewire::test(ViewPayment::class, ['record' => $payment->id])
            ->callAction('acceptAmount', ['amount' => '14,50', 'currency' => 'same'])->assertHasNoFormErrors();
        $this->assertSame([PaymentStatus::Confirmed, 1450], [$payment->refresh()->status, $payment->amount]);
    }

    public function test_a_colleague_accepts_the_amount_someone_typed(): void
    {
        config(['billing.confirmation.second_person' => true]);
        $payment = $this->toCheck(null);
        $data = ['amount' => '14.50', 'currency' => 'same'];

        Livewire::test(ViewPayment::class, ['record' => $payment->id])->callAction('acceptAmount', $data)->assertNotified('Amount saved. Someone else must now accept it.');
        Livewire::test(ViewPayment::class, ['record' => $payment->id])->assertSee(Money::format(1450, 'GHS'))
            ->callAction('acceptAmount', $data)->assertNotified('You entered this amount, so someone else must accept it.');
        $this->assertSame(PaymentStatus::AmountToCheck, $payment->refresh()->status);

        $this->actingAs($this->user('Abena'));
        Livewire::test(ViewPayment::class, ['record' => $payment->id])->callAction('acceptAmount', $data)->assertNotified('Payment confirmed.');
        $this->assertSame([PaymentStatus::Confirmed, 1450], [$payment->refresh()->status, $payment->amount]);
    }

    public function test_another_currency_only_offers_to_close(): void
    {
        $payment = $this->toCheck(1500, 'NGN');

        Livewire::test(ViewPayment::class, ['record' => $payment->id])
            ->assertActionHidden('acceptAmount')
            ->assertActionHasLabel('voidPayment', 'Close without cover')
            ->callAction('voidPayment', ['reason' => 'Refunded at the provider'])->assertHasNoFormErrors();

        $this->assertSame(PaymentStatus::Void, $payment->refresh()->status);
    }

    public function test_the_actions_follow_the_rights(): void
    {
        $payment = $this->toCheck();
        Gate::define('billing.confirm', fn (): bool => false);
        Gate::define('billing.void', fn (): bool => false);

        Livewire::test(ViewPayment::class, ['record' => $payment->id])->assertActionHidden('acceptAmount')->assertActionHidden('voidPayment');
    }

    public function test_an_old_failed_payment_can_be_found_and_asked_about(): void
    {
        $old = $this->startCheckout();
        $old->forceFill(['status' => PaymentStatus::Failed, 'failure_reason' => FailureReason::AmountMismatch->value, 'failed_at' => now()])->save();
        $declined = $this->startCheckout();
        app(OnlinePaymentSettler::class)->abandon($declined);
        Http::fake(['api.paystack.co/transaction/verify/*' => Http::response(['status' => true, 'data' => [
            'status' => 'success', 'reference' => $old->reference, 'amount' => 1400, 'currency' => 'GHS', 'id' => 1,
        ]])]);

        Livewire::test(ListPayments::class)
            ->filterTable('failure_reason', FailureReason::AmountMismatch->value)
            ->assertCanSeeTableRecords([$old])->assertCanNotSeeTableRecords([$declined])
            ->callAction(TestAction::make('askProviderAgain')->table($old))
            ->assertNotified('The provider says this was paid. Check the amount.');
        Livewire::test(ViewPayment::class, ['record' => $declined->id])->assertActionHidden('askProviderAgain');

        $this->assertSame(PaymentStatus::AmountToCheck, $old->refresh()->status);
    }
}
