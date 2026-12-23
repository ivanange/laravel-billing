<?php

declare(strict_types=1);

namespace Ivanange\Billing\Tests\Feature\Filament;

use Filament\Actions\Testing\TestAction;
use Ivanange\Billing\Filament\Resources\Payments\Pages\ListPayments;
use Ivanange\Billing\Filament\Resources\Payments\Pages\ViewPayment;
use Ivanange\Billing\Services\PayLinks;
use Ivanange\Billing\Support\Money;
use Ivanange\Billing\Tests\FilamentTestCase;
use Ivanange\Billing\Tests\Fixtures\Filament\Pages\ListMembers;
use Ivanange\Billing\Tests\Support\OnlineHelpers;
use Livewire\Livewire;
use Orchestra\Testbench\Attributes\DefineEnvironment;

class ExtensibilityScreensTest extends FilamentTestCase
{
    use OnlineHelpers;

    protected function withoutRoutes($app): void
    {
        $app['config']->set('billing.routes.register', ['admin' => false, 'pay' => false, 'webhooks' => false]);
    }

    public function test_the_links_are_offered_while_their_routes_exist(): void
    {
        $payment = $this->record(['proofPath' => 'billing/proofs/x.pdf']);

        Livewire::test(ViewPayment::class, ['record' => $payment->id])->assertSee(__('billing::billing.ui.payment.download_proof'));
        Livewire::test(ListMembers::class)->assertActionVisible(TestAction::make('payLink')->table($this->member('Efua')));
    }

    #[DefineEnvironment('withoutRoutes')]
    public function test_the_links_are_not_offered_without_their_routes(): void
    {
        $payment = $this->record(['proofPath' => 'billing/proofs/x.pdf']);

        Livewire::test(ViewPayment::class, ['record' => $payment->id])->assertOk()->assertDontSee(__('billing::billing.ui.payment.download_proof'));
        Livewire::test(ListMembers::class)->assertActionHidden(TestAction::make('payLink')->table($this->member('Efua')));
    }

    public function test_an_apps_own_amount_format_is_used_on_admin_screens_and_pay_pages(): void
    {
        Money::formatUsing(fn (int $minor, string $currency): string => "<{$minor} {$currency}>");
        $payment = $this->record(['amountPerBillable' => 777]);
        $price = $this->monthlyPrice(amount: 888);

        Livewire::test(ListPayments::class)->assertSee('<777 GHS>');
        Livewire::test(ViewPayment::class, ['record' => $payment->id])->assertSee('<777 GHS>');
        $this->get(app(PayLinks::class)->make($this->member('Efua'), $price->plan, $price))->assertSee('<888 GHS>');
    }
}
