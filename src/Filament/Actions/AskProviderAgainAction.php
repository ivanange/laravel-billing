<?php

declare(strict_types=1);

namespace Ivanange\Billing\Filament\Actions;

use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Gate;
use Ivanange\Billing\Enums\PaymentStatus;
use Ivanange\Billing\Exceptions\BillingException;
use Ivanange\Billing\Models\Payment;
use Ivanange\Billing\Services\AmountChecker;

/**
 * For payments that failed because of their amount before "amount to check"
 * existed: the provider's answer confirms them or opens the check.
 */
class AskProviderAgainAction extends Action
{
    public static function getDefaultName(): ?string
    {
        return 'askProviderAgain';
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this
            ->label(__('billing::billing.ui.payment.ask_again'))
            ->icon(Heroicon::OutlinedArrowPath)
            ->color('warning')
            ->requiresConfirmation()
            ->modalDescription(__('billing::billing.ui.payment.ask_again_help'))
            ->visible(fn (Payment $record): bool => AmountChecker::canAskAgain($record) && Gate::allows('billing.confirm', $record))
            ->action(function (Payment $record, Action $action): void {
                Gate::authorize('billing.confirm', $record);

                try {
                    app(AmountChecker::class)->askAgain($record);
                } catch (BillingException $e) {
                    Notification::make()->danger()->title($e->getMessage())->send();
                    $action->halt();

                    return;
                }

                match ($record->status) {
                    PaymentStatus::Confirmed => Notification::make()->success()->title(__('billing::billing.ui.payment.confirmed'))->send(),
                    PaymentStatus::AmountToCheck => Notification::make()->warning()->title(__('billing::billing.ui.payment.ask_again_to_check'))->send(),
                    default => Notification::make()->warning()->title(__('billing::billing.ui.payment.ask_again_unchanged'))->send(),
                };
            });
    }
}
