<?php

declare(strict_types=1);

namespace Ivanange\Billing\Filament\Actions;

use Filament\Actions\Action;
use Filament\Support\Icons\Heroicon;
use Ivanange\Billing\Enums\SubscriptionStatus;
use Ivanange\Billing\Filament\Concerns\ManagesSubscription;
use Ivanange\Billing\Models\Subscription;
use Ivanange\Billing\Services\SubscriptionManager;

class CancelSubscriptionAction extends Action
{
    use ManagesSubscription;

    public static function getDefaultName(): ?string
    {
        return 'cancelSubscription';
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this
            ->label(__('billing::billing.ui.subscription.cancel'))
            ->icon(Heroicon::OutlinedPauseCircle)
            ->color('warning')
            ->requiresConfirmation()
            ->modalDescription(__('billing::billing.ui.subscription.cancel_help'))
            ->schema([self::reasonField()])
            ->visible(fn (Subscription $record): bool => $record->status === SubscriptionStatus::Active && self::mayManage($record))
            ->runs(fn (Subscription $record, array $data) => app(SubscriptionManager::class)->cancel($record, $data['reason'] ?? null, auth()->user()), 'cancel_done');
    }
}
