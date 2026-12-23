<?php

declare(strict_types=1);

namespace Ivanange\Billing\Filament\Actions;

use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Gate;
use Ivanange\Billing\Enums\PaymentStatus;
use Ivanange\Billing\Exceptions\BillingException;
use Ivanange\Billing\Models\Payment;
use Ivanange\Billing\Services\AmountChecker;
use Ivanange\Billing\Support\Money;

/**
 * Accepts the amount received for a payment "to check". When the provider's
 * figure cannot be read, the person types what its dashboard shows.
 */
class AcceptAmountAction extends Action
{
    private const SAME = 'same';

    private const OTHER = 'other';

    public static function getDefaultName(): ?string
    {
        return 'acceptAmount';
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this
            ->label(__('billing::billing.ui.payment.accept_amount'))
            ->icon(Heroicon::OutlinedCheckBadge)
            ->color('success')
            ->requiresConfirmation()
            ->modalDescription(fn (Payment $record): string => $record->reportedAmount() === null
                ? __('billing::billing.ui.payment.accept_amount_enter_help', ['expected' => $record->formattedAmount()])
                : __('billing::billing.ui.payment.accept_amount_help', [
                    'expected' => $record->formattedAmount(),
                    'reported' => Money::format($record->reportedAmount(), $record->currency),
                ]))
            ->schema(fn (Payment $record): array => $record->reportedAmount() === null ? self::fields($record) : [
                // What staff read above. If the provider corrects it meanwhile, accepting is refused.
                Hidden::make('shown')->default($record->reportedAmount()),
            ])
            ->visible(fn (Payment $record): bool => $record->status === PaymentStatus::AmountToCheck
                && ! $record->reportedInAnotherCurrency()
                && $record->reportedAmount() !== 0
                && Gate::allows('billing.confirm', $record))
            ->action(function (Payment $record, array $data, Action $action): void {
                Gate::authorize('billing.confirm', $record);

                try {
                    $amount = isset($data['amount']) ? Money::toMinor((string) $data['amount'], $record->currency) : (int) ($data['shown'] ?? 0);

                    app(AmountChecker::class)->accept($record, auth()->user(), $amount, $record->currency);
                } catch (BillingException $e) {
                    Notification::make()->danger()->title($e->getMessage())->send();

                    // A typed form stays open to be corrected. The other one closes: it holds the old figure.
                    isset($data['amount']) ? $action->halt() : $action->cancel();

                    return;
                }

                Notification::make()->success()
                    ->title(__($record->status === PaymentStatus::Confirmed
                        ? 'billing::billing.ui.payment.confirmed'
                        : 'billing::billing.ui.payment.amount_entered'))
                    ->send();
            });
    }

    /** @return list<TextInput|Radio> */
    private static function fields(Payment $record): array
    {
        $entered = $record->receivedAmount();

        return [
            TextInput::make('amount')
                ->label(__('billing::billing.ui.payment.amount_at_provider'))
                ->inputMode('decimal')
                ->default($entered === null ? null : Money::toDecimal($entered, $record->currency))
                ->required()
                ->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail) use ($record): void {
                    if (($error = Money::error($value, $record->currency)) !== null) {
                        $fail($error);
                    }
                })
                ->suffix($record->currency),
            Radio::make('currency')
                ->label(__('billing::billing.ui.payment.currency_at_provider'))
                ->options([
                    self::SAME => $record->currency,
                    self::OTHER => __('billing::billing.ui.payment.other_currency'),
                ])
                ->required()
                ->in([self::SAME])
                ->validationMessages(['in' => __('billing::billing.errors.amount_other_currency', ['currency' => $record->currency])]),
        ];
    }
}
