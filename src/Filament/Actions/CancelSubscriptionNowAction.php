<?php

declare(strict_types=1);

namespace Ivanange\Billing\Filament\Actions;

use Filament\Actions\Action;
use Filament\Support\Icons\Heroicon;
use Ivanange\Billing\Filament\Concerns\ManagesSubscription;
use Ivanange\Billing\Models\Subscription;
use Ivanange\Billing\Services\SubscriptionManager;

class CancelSubscriptionNowAction extends Action
{
    use ManagesSubscription;

    public static function getDefaultName(): ?string
    {
        return 'cancelSubscriptionNow';
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this
            ->label(__('billing::billing.ui.subscription.cancel_now'))
            ->icon(Heroicon::OutlinedXCircle)
            ->color('danger')
            ->requiresConfirmation()
            ->modalDescription(__('billing::billing.ui.subscription.cancel_now_help'))
            ->schema([self::reasonField()])
            ->visible(fn (Subscription $record): bool => $record->hasCoverLeft() && self::mayManage($record))
            ->runs(fn (Subscription $record, array $data) => app(SubscriptionManager::class)->cancelNow($record, $data['reason'] ?? null, auth()->user()), 'cancel_now_done');
    }
}
