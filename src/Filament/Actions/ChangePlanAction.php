<?php

declare(strict_types=1);

namespace Ivanange\Billing\Filament\Actions;

use Filament\Actions\Action;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Support\Icons\Heroicon;
use Ivanange\Billing\Billing;
use Ivanange\Billing\Contracts\Billable;
use Ivanange\Billing\Enums\SubscriptionStatus;
use Ivanange\Billing\Filament\Concerns\ManagesSubscription;
use Ivanange\Billing\Models\Plan;
use Ivanange\Billing\Models\Subscription;
use Ivanange\Billing\Services\SubscriptionManager;

class ChangePlanAction extends Action
{
    use ManagesSubscription;

    public static function getDefaultName(): ?string
    {
        return 'changePlan';
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this
            ->label(__('billing::billing.ui.subscription.change_plan'))
            ->icon(Heroicon::OutlinedArrowsRightLeft)
            ->modalDescription(__('billing::billing.ui.subscription.change_plan_help'))
            ->schema([
                Select::make('plan_id')
                    ->label(__('billing::billing.ui.subscription.new_plan'))
                    ->options(fn (Subscription $record): array => self::plansFor($record))
                    ->required(),
                Radio::make('when')
                    ->label(__('billing::billing.ui.subscription.change_when'))
                    ->options([
                        'end' => __('billing::billing.ui.subscription.change_at_end'),
                        'now' => __('billing::billing.ui.subscription.change_now'),
                    ])
                    ->descriptions([
                        'now' => __('billing::billing.ui.subscription.change_now_help'),
                    ])
                    ->default('end')
                    ->required(),
                self::reasonField(),
            ])
            ->visible(fn (Subscription $record): bool => $record->status === SubscriptionStatus::Active && self::mayManage($record))
            ->runs(fn (Subscription $record, array $data) => app(SubscriptionManager::class)->changePlan(
                $record,
                Billing::query('plan')->findOrFail($data['plan_id']),
                $data['when'] === 'now',
                $data['reason'] ?? null,
                auth()->user(),
            ), 'change_plan_done');
    }

    /**
     * Plans this customer can move to. The service checks again.
     *
     * @return array<int|string, string>
     */
    private static function plansFor(Subscription $subscription): array
    {
        $billable = $subscription->billable;

        if (! $billable instanceof Billable) {
            return [];
        }

        return Billing::query('plan')
            ->where('is_active', true)
            ->where('currency', $subscription->plan->currency)
            ->whereKeyNot($subscription->getAttribute('plan_id'))
            ->orderBy('name')
            ->get()
            ->filter(fn (Plan $plan): bool => $plan->accepts($billable))
            ->mapWithKeys(fn (Plan $plan): array => [$plan->getKey() => $plan->name])
            ->all();
    }
}
