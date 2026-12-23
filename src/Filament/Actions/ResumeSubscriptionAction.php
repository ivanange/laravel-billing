<?php

declare(strict_types=1);

namespace Ivanange\Billing\Filament\Actions;

use Filament\Actions\Action;
use Filament\Support\Icons\Heroicon;
use Ivanange\Billing\Enums\SubscriptionStatus;
use Ivanange\Billing\Filament\Concerns\ManagesSubscription;
use Ivanange\Billing\Models\Subscription;
use Ivanange\Billing\Services\SubscriptionManager;

class ResumeSubscriptionAction extends Action
{
    use ManagesSubscription;

    public static function getDefaultName(): ?string
    {
        return 'resumeSubscription';
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this
            ->label(__('billing::billing.ui.subscription.resume'))
            ->icon(Heroicon::OutlinedPlayCircle)
            ->color('success')
            ->requiresConfirmation()
            ->modalDescription(__('billing::billing.ui.subscription.resume_help'))
            ->visible(fn (Subscription $record): bool => $record->status === SubscriptionStatus::Cancelled && self::mayManage($record))
            ->runs(fn (Subscription $record) => app(SubscriptionManager::class)->resume($record), 'resume_done');
    }
}
