<?php

declare(strict_types=1);

namespace Ivanange\Billing\Tests\Feature\Filament;

use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\Gate;
use Ivanange\Billing\Enums\SubscriptionStatus;
use Ivanange\Billing\Filament\Resources\Subscriptions\Pages\ListSubscriptions;
use Ivanange\Billing\Models\Plan;
use Ivanange\Billing\Models\Subscription;
use Ivanange\Billing\Services\SubscriptionManager;
use Ivanange\Billing\Tests\FilamentTestCase;
use Livewire\Livewire;

class SubscriptionActionsTest extends FilamentTestCase
{
    private const ACTIONS = ['cancelSubscription', 'cancelSubscriptionNow', 'resumeSubscription', 'changePlan'];

    private function subscription(): Subscription
    {
        $this->record();

        return Subscription::query()->sole();
    }

    private function on(string $action, Subscription $subscription): TestAction
    {
        return TestAction::make($action)->table($subscription);
    }

    public function test_cancel_then_resume(): void
    {
        $subscription = $this->subscription();

        Livewire::test(ListSubscriptions::class)
            ->assertActionHidden($this->on('resumeSubscription', $subscription))
            ->callAction($this->on('cancelSubscription', $subscription), ['reason' => 'Moved away'])
            ->assertHasNoFormErrors();
        $subscription->refresh();
        $this->assertSame([SubscriptionStatus::Cancelled, 'Moved away', '2026-04-09'], [$subscription->status, $subscription->cancel_reason, $subscription->paid_until->toDateString()]);

        Livewire::test(ListSubscriptions::class)
            ->assertActionHidden($this->on('changePlan', $subscription))
            ->callAction($this->on('resumeSubscription', $subscription));
        $this->assertSame(SubscriptionStatus::Active, $subscription->refresh()->status);
    }

    public function test_end_cover_today(): void
    {
        $subscription = $this->subscription();

        Livewire::test(ListSubscriptions::class)->callAction($this->on('cancelSubscriptionNow', $subscription));

        $this->assertSame('2026-03-10', $subscription->refresh()->paid_until->toDateString());
        Livewire::test(ListSubscriptions::class)->assertActionHidden($this->on('cancelSubscriptionNow', $subscription));
    }

    public function test_change_plan_accepts_only_a_plan_the_customer_can_have(): void
    {
        $subscription = $this->subscription();
        $pro = $this->plan(['name' => 'Pro']);
        $foreign = $this->plan(['name' => 'Foreign', 'currency' => 'XAF']);
        $change = fn (Plan $plan) => Livewire::test(ListSubscriptions::class)
            ->callAction($this->on('changePlan', $subscription), ['plan_id' => $plan->id, 'when' => 'now']);

        $change($foreign)->assertHasFormErrors(['plan_id']);
        $change($pro)->assertHasNoFormErrors();

        $new = Subscription::query()->where('plan_id', $pro->id)->sole();
        $this->assertSame([SubscriptionStatus::Active, $subscription->id], [$new->status, $new->switched_from_id]);
        $this->assertSame('2026-03-10', $subscription->refresh()->paid_until->toDateString());

        Livewire::test(ListSubscriptions::class)->callAction($this->on('resumeSubscription', $subscription))
            ->assertNotified('This customer has moved to another plan. Use Change plan on the active subscription.');
        $this->assertSame(SubscriptionStatus::Cancelled, $subscription->refresh()->status);
    }

    public function test_end_cover_today_is_offered_on_a_plan_that_continues_another(): void
    {
        $old = $this->subscription();
        $new = app(SubscriptionManager::class)->changePlan($old, $this->plan(['name' => 'Pro']));

        Livewire::test(ListSubscriptions::class)
            ->assertActionVisible($this->on('cancelSubscriptionNow', $new))
            ->callAction($this->on('cancelSubscriptionNow', $new));

        $this->assertSame('2026-03-10', $old->refresh()->paid_until->toDateString());
    }

    public function test_none_of_the_actions_without_the_right(): void
    {
        Gate::define('billing.manage-subscriptions', fn (): bool => false);
        $active = $this->subscription();
        $page = Livewire::test(ListSubscriptions::class)->assertCanSeeTableRecords([$active]);
        array_map(fn (string $action) => $page->assertActionHidden($this->on($action, $active)), self::ACTIONS);

        app(SubscriptionManager::class)->cancel($active);
        $page = Livewire::test(ListSubscriptions::class);
        array_map(fn (string $action) => $page->assertActionHidden($this->on($action, $active)), self::ACTIONS);
    }

    public function test_the_state_filter_uses_the_scopes(): void
    {
        $plan = $this->plan();
        $gateway = $this->gateway();
        $this->record(['billables' => [$this->member('Ama'), $this->member('Esi')], 'plan' => $plan, 'gateway' => $gateway]);
        [$ama, $esi] = Subscription::query()->orderBy('id')->get()->all();
        app(SubscriptionManager::class)->cancel($ama);

        Livewire::test(ListSubscriptions::class)
            ->filterTable('state', 'cancelled')->assertCanSeeTableRecords([$ama])->assertCanNotSeeTableRecords([$esi])
            ->filterTable('state', 'active')->assertCanSeeTableRecords([$esi])->assertCanNotSeeTableRecords([$ama])
            ->filterTable('state', 'ended')->assertCanNotSeeTableRecords([$ama, $esi]);
    }
}
