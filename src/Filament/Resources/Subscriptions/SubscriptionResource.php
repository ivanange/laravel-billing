<?php

declare(strict_types=1);

namespace Ivanange\Billing\Filament\Resources\Subscriptions;

use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Actions\ActionGroup;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Ivanange\Billing\Billing;
use Ivanange\Billing\Enums\PeriodStatus;
use Ivanange\Billing\Enums\SubscriptionStatus;
use Ivanange\Billing\Filament\Actions\CancelSubscriptionAction;
use Ivanange\Billing\Filament\Actions\CancelSubscriptionNowAction;
use Ivanange\Billing\Filament\Actions\ChangePlanAction;
use Ivanange\Billing\Filament\Actions\ResumeSubscriptionAction;
use Ivanange\Billing\Filament\Concerns\GatedResource;
use Ivanange\Billing\Models\Subscription;
use Ivanange\Billing\Support\BillableName;

/**
 * Who is covered, on which plan, until when. Rows are changed only through
 * the actions, never edited.
 */
class SubscriptionResource extends Resource
{
    use GatedResource;

    /** Filter option => scope on Subscription. */
    private const STATES = [
        'active' => 'active',
        'grace' => 'onGracePeriod',
        'lapsed' => 'lapsed',
        'never_paid' => 'neverPaid',
        'cancelled' => 'cancelled',
        'ended' => 'ended',
    ];

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedShieldCheck;

    protected static ?int $navigationSort = 20;

    protected static ?string $slug = 'billing/subscriptions';

    public static function getModel(): string
    {
        return Billing::model('subscription');
    }

    protected static function ability(): string
    {
        return 'billing.view';
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function getModelLabel(): string
    {
        return __('billing::billing.ui.subscription.label');
    }

    public static function getPluralModelLabel(): string
    {
        return __('billing::billing.ui.subscription.plural');
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->with(['billable', 'plan'])
            ->withExists(['coveragePeriods as covered_now' => fn (Builder $q) => self::coveringToday($q)]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('paid_until')
            ->columns([
                TextColumn::make('billable')
                    ->label(__('billing::billing.ui.payment.for'))
                    ->formatStateUsing(fn (Subscription $record): string => BillableName::of($record->billable)),
                TextColumn::make('plan.name')->label(__('billing::billing.ui.plan.label')),
                TextColumn::make('status')
                    ->label(__('billing::billing.ui.payment.status'))
                    ->badge()
                    ->formatStateUsing(fn (SubscriptionStatus $state): string => $state->label())
                    ->color(fn (SubscriptionStatus $state): string => $state === SubscriptionStatus::Active ? 'success' : 'gray')
                    ->tooltip(fn (Subscription $record): ?string => $record->cancel_reason),
                TextColumn::make('paid_until')
                    ->label(__('billing::billing.ui.subscription.paid_until'))
                    // Just after a plan change, the date is the former plan's.
                    ->state(fn (Subscription $record): ?CarbonImmutable => $record->paid_until ?? ($record->switched_from_id === null ? null : $record->coverEndsOn()))
                    ->date()->sortable()->placeholder('—'),
                IconColumn::make('covered_now')->label(__('billing::billing.ui.subscription.covered_now'))->boolean(),
            ])
            ->filters([
                TernaryFilter::make('covered')
                    ->label(__('billing::billing.ui.subscription.covered_now'))
                    ->queries(
                        true: fn (Builder $q) => $q->whereHas('coveragePeriods', fn (Builder $p) => self::coveringToday($p)),
                        false: fn (Builder $q) => $q->whereDoesntHave('coveragePeriods', fn (Builder $p) => self::coveringToday($p)),
                    ),
                SelectFilter::make('state')
                    ->label(__('billing::billing.ui.payment.status'))
                    ->options(fn (): array => array_map(fn (string $key): string => __('billing::billing.ui.subscription.states.'.$key), array_combine(array_keys(self::STATES), array_keys(self::STATES))))
                    ->query(fn (Builder $query, array $data): Builder => isset(self::STATES[$data['value'] ?? '']) ? $query->scopes(self::STATES[$data['value']]) : $query),
                SelectFilter::make('plan_id')->label(__('billing::billing.ui.plan.label'))->relationship('plan', 'name'),
            ])
            ->recordActions([ActionGroup::make([ChangePlanAction::make(), CancelSubscriptionAction::make(), CancelSubscriptionNowAction::make(), ResumeSubscriptionAction::make()])]);
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $periods
     * @return Builder<TModel>
     */
    private static function coveringToday(Builder $periods): Builder
    {
        $today = CarbonImmutable::today();

        return $periods->where('status', PeriodStatus::Paid->value)
            ->where('starts_on', '<=', $today)
            ->where('grace_ends_on', '>=', $today);
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ListSubscriptions::route('/')];
    }
}
