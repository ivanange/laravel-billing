<?php

declare(strict_types=1);

namespace Ivanange\Billing\Filament\Concerns;

use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Gate;
use Ivanange\Billing\BillingServiceProvider;
use Ivanange\Billing\Exceptions\BillingException;
use Ivanange\Billing\Models\Subscription;

/** What the four subscription actions have in common. */
trait ManagesSubscription
{
    private static function mayManage(Subscription $subscription): bool
    {
        return Gate::allows(BillingServiceProvider::MANAGE_SUBSCRIPTIONS, $subscription);
    }

    private static function reasonField(): Textarea
    {
        return Textarea::make('reason')->label(__('billing::billing.ui.subscription.reason'))->maxLength(1000);
    }

    /** @param  Closure(Subscription, array<string, mixed>): mixed  $change */
    private function runs(Closure $change, string $done): static
    {
        return $this->action(function (Subscription $record, array $data, Action $action) use ($change, $done): void {
            Gate::authorize(BillingServiceProvider::MANAGE_SUBSCRIPTIONS, $record);

            try {
                $change($record, $data);
            } catch (BillingException $e) {
                Notification::make()->danger()->title($e->getMessage())->send();
                $action->halt();

                return;
            }

            Notification::make()->success()->title(__('billing::billing.ui.subscription.'.$done))->send();
        });
    }
}
