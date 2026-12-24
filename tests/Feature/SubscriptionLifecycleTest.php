<?php

declare(strict_types=1);

namespace Ivanange\Billing\Tests\Feature;

use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Ivanange\Billing\Data\ChargeResult;
use Ivanange\Billing\Enums\ChargeStatus;
use Ivanange\Billing\Enums\PaymentStatus;
use Ivanange\Billing\Enums\SubscriptionStatus;
use Ivanange\Billing\Events\CoverageExpiring;
use Ivanange\Billing\Events\CoverageLapsed;
use Ivanange\Billing\Events\SubscriptionCancelled;
use Ivanange\Billing\Events\SubscriptionResumed;
use Ivanange\Billing\Events\SubscriptionSwitched;
use Ivanange\Billing\Exceptions\BillingException;
use Ivanange\Billing\Exceptions\SubscriptionNotResumable;
use Ivanange\Billing\Models\CoveragePeriod;
use Ivanange\Billing\Models\GatewayInstance;
use Ivanange\Billing\Models\Payment;
use Ivanange\Billing\Models\Plan;
use Ivanange\Billing\Models\Subscription;
use Ivanange\Billing\Services\OnlinePaymentSettler;
use Ivanange\Billing\Services\PayLinks;
use Ivanange\Billing\Services\PaymentConfirmer;
use Ivanange\Billing\Services\SubscriptionManager;
use Ivanange\Billing\Tests\Fixtures\Member;
use Ivanange\Billing\Tests\Support\OnlineHelpers;
use Ivanange\Billing\Tests\TestCase;

class SubscriptionLifecycleTest extends TestCase
{
    use OnlineHelpers;

    private ?GatewayInstance $cash = null;

    private function manager(): SubscriptionManager
    {
        return app(SubscriptionManager::class);
    }

    private function cash(): GatewayInstance
    {
        return $this->cash ??= $this->gateway();
    }

    /** Paid for one month: 10 March to 9 April 2026 (31 days). */
    private function paid(?Member $member = null, ?Plan $plan = null, array $overrides = []): Subscription
    {
        $member ??= $this->member();
        $plan ??= $this->plan();
        $this->record($overrides + ['billables' => [$member], 'plan' => $plan, 'gateway' => $this->cash()]);

        return $member->subscriptionTo($plan) ?? $this->fail('no subscription');
    }

    private function on(string $date): void
    {
        CarbonImmutable::setTestNow($date.' 09:00:00');
    }

    /** @return list<array{string, string, string, string}> */
    private function periods(Subscription $subscription): array
    {
        return CoveragePeriod::query()->where('subscription_id', $subscription->id)->orderBy('id')->get()
            ->map(fn (CoveragePeriod $p): array => [$p->status->value, $p->starts_on->toDateString(), $p->ends_on->toDateString(), $p->grace_ends_on->toDateString()])
            ->all();
    }

    private function assertRefused(string $error, Closure $call): void
    {
        try {
            $call();
        } catch (BillingException $e) {
            $this->assertSame(__('billing::billing.errors.'.$error, ['billable' => 'Ama']), $e->getMessage());

            return;
        }

        $this->fail("Not refused: {$error}");
    }

    public function test_cancelling_keeps_the_cover_and_stops_reminders(): void
    {
        Event::fake([SubscriptionCancelled::class, CoverageExpiring::class]);
        $subscription = $this->paid();
        $by = $this->user();

        $this->manager()->cancel($subscription, ' Too expensive ', $by);

        $fresh = $subscription->fresh();
        $this->assertSame(SubscriptionStatus::Cancelled, $subscription->status);
        $this->assertSame(['Too expensive', (string) $by->getKey(), '2026-04-09'], [$fresh->cancel_reason, (string) $fresh->cancelled_by, $fresh->paid_until->toDateString()]);
        $this->assertTrue($subscription->covered(CarbonImmutable::parse('2026-04-09')));
        $this->artisan('billing:check-coverage', ['--date' => '2026-04-08']);
        Event::assertNotDispatched(CoverageExpiring::class);
        Event::assertDispatched(SubscriptionCancelled::class, fn (SubscriptionCancelled $e): bool => ! $e->coverEnded);
        $this->assertRefused('already_cancelled', fn () => $this->manager()->cancel($subscription));
        Event::assertDispatchedTimes(SubscriptionCancelled::class, 1);
    }

    public function test_cancelling_now_cuts_this_period_and_voids_the_next(): void
    {
        Event::fake([SubscriptionCancelled::class]);
        $member = $this->member();
        $plan = $this->plan(['grace_days' => 5]);
        $this->paid($member, $plan);
        $subscription = $this->paid($member, $plan);
        config(['billing.confirmation.second_person' => true]);
        $this->paid($member, $plan);
        $this->on('2026-03-20');

        $this->manager()->cancelNow($subscription);

        $this->assertSame([
            ['paid', '2026-03-10', '2026-03-20', '2026-03-20'],
            ['void', '2026-04-10', '2026-05-09', '2026-05-14'],
            ['pending', '2026-05-10', '2026-06-09', '2026-06-14'],
        ], $this->periods($subscription));
        $this->assertSame('2026-04-09', CoveragePeriod::query()->orderBy('id')->first()->original_ends_on->toDateString());
        $this->assertSame('2026-03-20', $subscription->paid_until->toDateString());
        $this->assertSame([PaymentStatus::Confirmed, PaymentStatus::Confirmed, PaymentStatus::Recorded], Payment::query()->orderBy('id')->get()->map->status->all());
        Event::assertDispatched(SubscriptionCancelled::class, fn (SubscriptionCancelled $e): bool => $e->coverEnded);

        $plan->update(['grace_days' => 30]);
        $this->assertSame('2026-03-20', $this->periods($subscription)[0][3], 'a cut period gets no grace back');
        $this->assertFalse($subscription->covered(CarbonImmutable::parse('2026-03-21')));
    }

    public function test_cancelling_now_in_grace_ends_the_grace_today(): void
    {
        $subscription = $this->paid(plan: $this->plan(['grace_days' => 10]));
        $this->on('2026-04-12');

        $this->manager()->cancelNow($subscription);

        $this->assertSame([['paid', '2026-03-10', '2026-04-09', '2026-04-12']], $this->periods($subscription));
        $subscription->plan->update(['grace_days' => 20]);
        $this->assertSame('2026-04-12', $this->periods($subscription)[0][3]);
    }

    public function test_cover_can_still_be_ended_after_a_plain_cancel(): void
    {
        $subscription = $this->manager()->cancel($this->paid());

        $this->manager()->cancelNow($subscription);

        $this->assertSame('2026-03-10', $subscription->paid_until->toDateString());
        $this->assertRefused('already_cancelled', fn () => $this->manager()->cancelNow($subscription));
    }

    public function test_only_a_cancelled_subscription_is_resumed(): void
    {
        Event::fake([SubscriptionResumed::class]);
        $subscription = $this->paid();

        try {
            $this->manager()->resume($subscription);
            $this->fail('resumed an active subscription');
        } catch (SubscriptionNotResumable) {
            Event::assertNotDispatched(SubscriptionResumed::class);
        }

        $this->manager()->cancelNow($subscription, 'mistake', $this->user());
        $this->manager()->resume($subscription);

        $fresh = $subscription->fresh();
        $this->assertSame([SubscriptionStatus::Active, null, null, null], [$fresh->status, $fresh->cancelled_at, $fresh->cancelled_by, $fresh->cancel_reason]);
        $this->assertSame('2026-03-10', $fresh->paid_until->toDateString(), 'ended cover does not come back');
        Event::assertDispatchedTimes(SubscriptionResumed::class, 1);
    }

    public function test_a_payment_resumes_only_when_made_after_the_cancellation(): void
    {
        Event::fake([SubscriptionResumed::class]);
        $member = $this->member();
        $plan = $this->plan();
        config(['billing.confirmation.second_person' => true]);
        $record = fn (): Payment => $this->record(['billables' => [$member], 'plan' => $plan, 'gateway' => $this->cash()]);
        $before = $record();
        $this->on('2026-03-11');
        $subscription = $this->manager()->cancel($member->subscriptionTo($plan));
        $this->on('2026-03-12');
        $after = $record();

        app(PaymentConfirmer::class)->confirm($before, $this->user());
        $subscription->refresh();
        $this->assertSame([SubscriptionStatus::Cancelled, '2026-04-09'], [$subscription->status, $subscription->paid_until->toDateString()]);

        app(PaymentConfirmer::class)->confirm($after, $this->user('Abena'));
        $this->assertSame(SubscriptionStatus::Active, $subscription->refresh()->status);
        Event::assertDispatchedTimes(SubscriptionResumed::class, 1);
    }

    public function test_changing_plan_continues_the_cover(): void
    {
        Event::fake([SubscriptionSwitched::class, SubscriptionCancelled::class]);
        $member = $this->member();
        $old = $this->paid($member);
        $pro = $this->plan(['name' => 'Pro']);

        $new = $this->manager()->changePlan($old, $pro, reason: 'Wants more');

        $this->assertSame([SubscriptionStatus::Cancelled, 'Wants more'], [$old->status, $old->cancel_reason]);
        $this->assertSame([SubscriptionStatus::Active, $old->id, null], [$new->status, $new->switched_from_id, $new->paid_until]);
        $this->assertSame('2026-04-09', $new->coverEndsOn()->toDateString());
        Event::assertDispatched(SubscriptionSwitched::class, fn (SubscriptionSwitched $e): bool => $e->from->is($old) && $e->to->is($new) && $e->unusedAmount === null);
        Event::assertNotDispatched(SubscriptionCancelled::class);

        $this->paid($member, $pro);
        $this->assertSame([['paid', '2026-04-10', '2026-05-09', '2026-05-09']], $this->periods($new));
        $this->assertSame([['paid', '2026-03-10', '2026-04-09', '2026-04-09']], $this->periods($old));
    }

    public function test_changing_at_once_ends_the_old_cover_and_reports_the_unused_amount(): void
    {
        Event::fake([SubscriptionSwitched::class]);
        $member = $this->member();
        $plan = $this->plan();
        $this->paid($member, $plan);
        $old = $this->paid($member, $plan);
        $this->on('2026-03-20');
        $pro = $this->plan(['name' => 'Pro']);

        $new = $this->manager()->changePlan($old, $pro, now: true);

        // 20 of 31 days left of 500, rounded down, and the whole next month.
        Event::assertDispatched(SubscriptionSwitched::class, fn (SubscriptionSwitched $e): bool => $e->unusedAmount === 322 + 500);
        $this->paid($member, $pro);
        $this->assertSame('2026-03-21', $this->periods($new)[0][1]);
    }

    public function test_cancelling_now_ends_the_cover_continued_from_the_former_plan(): void
    {
        Event::fake([SubscriptionCancelled::class]);
        $old = $this->paid();
        $new = $this->manager()->changePlan($old, $this->plan(['name' => 'B']));
        $this->on('2026-03-20');
        $this->assertTrue($new->hasCoverLeft());

        $this->manager()->cancelNow($new);

        $this->assertSame([['paid', '2026-03-10', '2026-03-20', '2026-03-20']], $this->periods($old));
        $this->assertSame('2026-03-20', $old->refresh()->paid_until->toDateString());
        $this->assertFalse($new->hasCoverLeft());
        Event::assertDispatched(SubscriptionCancelled::class, fn (SubscriptionCancelled $e): bool => $e->subscription->is($new) && $e->coverEnded);
    }

    public function test_changing_at_once_from_an_unpaid_plan_ends_and_counts_the_cover_it_continues(): void
    {
        Event::fake([SubscriptionSwitched::class]);
        $member = $this->member();
        $onA = $this->paid($member);
        $onB = $this->manager()->changePlan($onA, $this->plan(['name' => 'B']));
        $this->on('2026-03-20');
        $c = $this->plan(['name' => 'C']);

        $onC = $this->manager()->changePlan($onB, $c, now: true);

        $this->assertSame([['paid', '2026-03-10', '2026-03-20', '2026-03-20']], $this->periods($onA));
        Event::assertDispatched(SubscriptionSwitched::class, fn (SubscriptionSwitched $e): bool => $e->to->is($onC) && $e->unusedAmount === 322);
        $this->paid($member, $c);
        $this->assertSame('2026-03-21', $this->periods($onC)[0][1]);
    }

    public function test_going_back_at_once_keeps_what_was_paid_on_that_plan(): void
    {
        Event::fake([SubscriptionSwitched::class]);
        $onA = $this->paid();
        $onB = $this->manager()->changePlan($onA, $this->plan(['name' => 'B']));

        $again = $this->manager()->changePlan($onB, $onA->plan, now: true);

        $this->assertSame([['paid', '2026-03-10', '2026-04-09', '2026-04-09']], $this->periods($again));
        $this->assertSame('2026-04-09', $again->paid_until->toDateString());
        Event::assertDispatched(SubscriptionSwitched::class, fn (SubscriptionSwitched $e): bool => $e->to->is($onA) && $e->unusedAmount === 0);
    }

    public function test_ending_cover_never_touches_a_former_plan_that_is_active_again(): void
    {
        $onA = $this->paid();
        $onB = $this->manager()->changePlan($onA, $this->plan(['name' => 'B']));
        $this->manager()->cancel($onB);
        $this->manager()->resume($onA);

        $this->assertFalse($onB->hasCoverLeft());
        $this->assertRefused('already_cancelled', fn () => $this->manager()->cancelNow($onB));
        $this->assertSame('2026-04-09', $this->periods($onA)[0][2]);
    }

    public function test_going_back_reuses_the_first_subscription_and_never_loops(): void
    {
        $member = $this->member();
        $a = $this->plan(['name' => 'A']);
        $b = $this->plan(['name' => 'B']);
        $onA = $this->paid($member, $a);
        $onB = $this->manager()->changePlan($onA, $b);
        $this->paid($member, $b);

        $again = $this->manager()->changePlan($onB, $a);

        $this->assertTrue($again->is($onA));
        $this->assertSame(2, Subscription::query()->count());
        $this->assertSame([SubscriptionStatus::Active, null, $onB->id], [$again->status, $again->cancelled_at, $again->switched_from_id]);
        $this->assertSame('2026-05-09', $again->coverEndsOn()->toDateString(), 'the later cover, on B');
        $this->paid($member, $a);
        $this->assertSame('2026-05-10', $this->periods($again)[1][1]);
        $this->assertRefused('former_plan', fn () => $this->manager()->resume($onB));
    }

    public function test_two_changes_before_paying_continue_the_first_cover(): void
    {
        $member = $this->member();
        $c = $this->plan(['name' => 'C']);
        $onA = $this->paid($member);
        $onC = $this->manager()->changePlan($this->manager()->changePlan($onA, $this->plan(['name' => 'B'])), $c);

        $this->paid($member, $c);

        $this->assertSame('2026-04-10', $this->periods($onC)[0][1]);
        $this->assertRefused('former_plan', fn () => $this->manager()->resume($onA));
    }

    public function test_a_gap_is_not_back_paid_and_a_chosen_date_wins(): void
    {
        $member = $this->member();
        $pro = $this->plan(['name' => 'Pro']);
        $new = $this->manager()->changePlan($this->paid($member), $pro);
        $this->on('2026-05-01');

        $this->paid($member, $pro);
        $this->paid($member, $pro, ['startsOn' => CarbonImmutable::parse('2026-07-01')]);

        $this->assertSame(['2026-05-01', '2026-07-01'], array_column($this->periods($new), 1));
    }

    public function test_impossible_changes_are_refused_and_change_nothing(): void
    {
        $member = $this->member();
        $plan = $this->plan();
        $other = $this->plan(['name' => 'Other']);
        $subscription = $this->paid($member, $plan);
        $this->paid($member, $other);
        $before = Subscription::query()->orderBy('id')->get()->toArray();
        $to = fn (Plan $p) => fn () => $this->manager()->changePlan($subscription, $p, now: true);

        $this->assertRefused('same_plan', $to($plan));
        $this->assertRefused('already_on_plan', $to($other));
        $this->assertRefused('plan_other_currency', $to($this->plan(['name' => 'XAF', 'currency' => 'XAF'])));
        $this->assertRefused('plan_inactive', $to($this->plan(['name' => 'Off', 'is_active' => false])));
        $this->assertRefused('plan_does_not_accept', $to($this->plan(['name' => 'Schools', 'billable_type' => 'school'])));
        $this->assertSame($before, Subscription::query()->orderBy('id')->get()->toArray());
        $this->assertSame('2026-04-09', $this->periods($subscription)[0][2]);

        $this->manager()->cancel($subscription);
        $this->assertRefused('resume_before_change', $to($this->plan(['name' => 'New'])));
    }

    public function test_no_payment_is_recorded_on_the_former_plan_until_the_new_one_is_cancelled(): void
    {
        $member = $this->member();
        $plan = $this->plan();
        $old = $this->paid($member, $plan);
        $new = $this->manager()->changePlan($old, $this->plan(['name' => 'Pro']));

        $this->assertRefused('former_plan_of', fn () => $this->paid($member, $plan));
        $this->assertSame([1, 1], [Payment::query()->count(), CoveragePeriod::query()->count()]);

        $this->manager()->cancel($new);
        $this->on('2026-03-11');
        $this->paid($member, $plan);
        $this->assertSame(SubscriptionStatus::Active, $old->refresh()->status);
    }

    public function test_an_old_pay_link_and_an_open_form_are_refused(): void
    {
        config(['billing.gateways.one_active_per_provider' => false]);
        $member = $this->member();
        $price = $this->monthlyPrice();
        $paystack = $this->paystack();
        $old = $this->paid($member, $price->plan);
        $url = app(PayLinks::class)->make($member, $price->plan, $price);
        $this->get($url)->assertOk()->assertSee('name="email"', false);
        $this->manager()->changePlan($old, $this->plan(['name' => 'Pro']));
        Http::fake();

        $this->from($url)->post($url, ['choice' => "{$paystack->id}:mobile_money", 'email' => 'ama@example.test'])
            ->assertRedirect($url)
            ->assertSessionHasErrors(['choice' => 'Your plan has changed. Ask for a new link.']);
        $this->get($url)->assertOk()->assertSee('Your plan has changed. Ask for a new link.')->assertDontSee('name="email"', false);

        $this->assertSame(1, Payment::query()->count());
        Http::assertNothingSent();
    }

    public function test_a_payment_started_before_the_change_gives_its_cover_only(): void
    {
        $member = $this->member();
        $price = $this->monthlyPrice();
        $old = $this->paid($member, $price->plan);
        config(['billing.gateways.one_active_per_provider' => false]);
        $payment = $this->startCheckout($member, price: $price);
        $this->on('2026-03-11');
        $this->manager()->changePlan($old, $this->plan(['name' => 'Pro']));

        app(OnlinePaymentSettler::class)->settle($payment, new ChargeResult(ChargeStatus::Succeeded, (string) $payment->reference, 1500, 'GHS', 'x'));

        $old->refresh();
        $this->assertSame([SubscriptionStatus::Cancelled, '2026-05-09'], [$old->status, $old->paid_until->toDateString()]);
    }

    public function test_reminders_after_a_change_carry_the_new_subscription_once(): void
    {
        Event::fake([CoverageExpiring::class, CoverageLapsed::class]);
        $new = $this->manager()->changePlan($this->paid(), $this->plan(['name' => 'Pro']));

        $this->artisan('billing:check-coverage', ['--date' => '2026-03-20'])->expectsOutput('Expiring: 0, lapsed: 0.');
        $this->artisan('billing:check-coverage', ['--date' => '2026-04-08'])->expectsOutput('Expiring: 1, lapsed: 0.');
        $this->artisan('billing:check-coverage', ['--date' => '2026-04-08'])->expectsOutput('Expiring: 0, lapsed: 0.');
        $this->artisan('billing:check-coverage', ['--date' => '2026-04-10'])->expectsOutput('Expiring: 0, lapsed: 1.');
        $this->artisan('billing:check-coverage', ['--date' => '2026-04-10'])->expectsOutput('Expiring: 0, lapsed: 0.');

        Event::assertDispatched(CoverageExpiring::class, fn (CoverageExpiring $e): bool => $e->subscription->is($new));
        Event::assertDispatched(CoverageLapsed::class, fn (CoverageLapsed $e): bool => $e->subscription->is($new));
    }

    public function test_each_question_and_its_scope_agree(): void
    {
        $plan = $this->plan(['grace_days' => 5]);
        $start = fn (string $date): array => ['startsOn' => CarbonImmutable::parse($date)];
        $rows = [
            'running' => $this->paid($this->member('running'), $plan),
            'expiring' => $this->paid($this->member('expiring'), $plan, $start('2026-02-12')),
            'grace' => $this->paid($this->member('grace'), $plan, $start('2026-02-07')),
            'last grace day' => $this->paid($this->member('last grace day'), $plan, $start('2026-02-06')),
            'lapsed' => $this->paid($this->member('lapsed'), $plan, $start('2026-01-05')),
            'future' => $this->paid($this->member('future'), $plan, $start('2026-06-01')),
            'cancelled' => $this->manager()->cancel($this->paid($this->member('cancelled'), $plan)),
            'ended' => $this->manager()->cancel($this->paid($this->member('ended'), $plan, $start('2026-01-05'))),
            'unpaid' => $this->manager()->changePlan($this->paid($this->member('unpaid'), $plan), $this->plan(['name' => 'Pro'])),
        ];
        $former = $rows['unpaid']->switchedFrom;
        $expected = [
            'active' => ['running', 'expiring', 'grace', 'last grace day', 'lapsed', 'future', 'unpaid'],
            'cancelled' => ['cancelled', 'ended'],
            'covered' => ['running', 'expiring', 'grace', 'last grace day', 'cancelled'],
            'onGracePeriod' => ['grace', 'last grace day'],
            'lapsed' => ['lapsed'],
            'ended' => ['ended'],
            'neverPaid' => ['unpaid'],
            'expiringWithin' => ['expiring'],
        ];

        foreach ($expected as $question => $names) {
            $arguments = $question === 'expiringWithin' ? [3] : [];
            $selected = Subscription::query()->whereKeyNot($former->id)->{$question}(...$arguments)->pluck('id')->all();

            $this->assertEqualsCanonicalizing(array_map(fn (string $name) => $rows[$name]->id, $names), $selected, "scope {$question}");
            $this->assertSame($names, array_keys(array_filter($rows, fn (Subscription $s): bool => $s->{$question}(...$arguments))), "method {$question}");
        }

        $this->assertTrue($rows['running']->lapsed(CarbonImmutable::parse('2026-04-15')));
        $this->assertFalse($rows['running']->lapsed(CarbonImmutable::parse('2026-04-14')));
    }

    public function test_the_new_right_follows_manage_unless_defined(): void
    {
        $kofi = $this->user('Kofi');
        $abena = $this->user('Abena');
        $subscription = $this->paid();
        Gate::define('billing.manage', fn ($user): bool => $user->is($kofi));

        $this->assertTrue(Gate::forUser($kofi)->allows('billing.manage-subscriptions', $subscription));
        $this->assertFalse(Gate::forUser($abena)->allows('billing.manage-subscriptions', $subscription));

        Gate::define('billing.manage-subscriptions', fn ($user): bool => $user->is($abena));
        $this->assertTrue(Gate::forUser($abena)->allows('billing.manage-subscriptions', $subscription));
    }
}
