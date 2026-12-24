<?php

declare(strict_types=1);

namespace Ivanange\Billing\Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Ivanange\Billing\Billing;
use Ivanange\Billing\Enums\PaymentStatus;
use Ivanange\Billing\Events\CoverageExtended;
use Ivanange\Billing\Events\PaymentAmountToCheck;
use Ivanange\Billing\Events\PaymentConfirmed;
use Ivanange\Billing\Events\PaymentRecorded;
use Ivanange\Billing\Events\PaymentRefunded;
use Ivanange\Billing\Events\SubscriptionResumed;
use Ivanange\Billing\Events\SubscriptionSwitched;
use Ivanange\Billing\Exceptions\BillingException;
use Ivanange\Billing\Gateways\GatewayActivation;
use Ivanange\Billing\Models\CoveragePeriod;
use Ivanange\Billing\Models\Payment;
use Ivanange\Billing\Services\PayLinks;
use Ivanange\Billing\Services\PaymentConfirmer;
use Ivanange\Billing\Services\PaymentRefunder;
use Ivanange\Billing\Services\PaymentVoider;
use Ivanange\Billing\Services\SubscriptionManager;
use Ivanange\Billing\Support\Transaction;
use Ivanange\Billing\Testing\FakeBilling;
use Ivanange\Billing\Tests\Support\Conflicts;
use Ivanange\Billing\Tests\Support\OnlineHelpers;
use Ivanange\Billing\Tests\TestCase;
use RuntimeException;

class TransactionRetryTest extends TestCase
{
    use Conflicts;
    use OnlineHelpers;

    private function pendingOnline(FakeBilling $billing): Payment
    {
        $billing->staysPending();
        $price = $this->monthlyPrice();
        $link = app(PayLinks::class)->make($this->member(), $price->plan, $price);
        $this->post($link, ['choice' => $billing->choice()]);
        $payment = Payment::query()->sole();
        $billing->succeeds();

        return $payment;
    }

    public function test_a_confirmation_tried_again_gives_one_event_one_receipt_and_one_period(): void
    {
        config(['billing.confirmation.second_person' => true]);
        $payment = $this->record();
        Event::fake([PaymentConfirmed::class, CoverageExtended::class]);
        $conflict = $this->conflictOn('tally_sequences', 2);

        app(PaymentConfirmer::class)->confirm($payment, $this->user());

        $this->assertSame(2, $conflict->seen);
        $this->assertSame('RCT-2026-000001', $payment->refresh()->receipt_number);
        $this->assertSame(1, (int) DB::table('tally_sequences')->sole()->last);
        $this->assertSame(1, CoveragePeriod::query()->count());
        Event::assertDispatchedTimes(PaymentConfirmed::class, 1);
        Event::assertDispatchedTimes(CoverageExtended::class, 1);
    }

    public function test_a_recording_tried_again_saves_one_payment(): void
    {
        Event::fake([PaymentRecorded::class, PaymentConfirmed::class]);
        $conflict = $this->conflictOn('tally_payment_allocations', 1);

        $this->record();

        $this->assertSame(1, $conflict->seen);
        $this->assertSame(1, Payment::query()->count());
        $this->assertSame(1, CoveragePeriod::query()->count());
        Event::assertDispatchedTimes(PaymentRecorded::class, 1);
        Event::assertDispatchedTimes(PaymentConfirmed::class, 1);
    }

    public function test_a_payment_that_resumes_a_subscription_announces_it_once(): void
    {
        config(['billing.confirmation.second_person' => true]);
        $member = $this->member();
        $plan = $this->plan();
        $gateway = $this->gateway();
        $by = $this->user();
        $first = $this->record(['billables' => [$member], 'plan' => $plan, 'gateway' => $gateway]);
        app(PaymentConfirmer::class)->confirm($first, $by);
        app(SubscriptionManager::class)->cancel($member->subscriptions()->sole());
        $this->travel(1)->minutes();
        $second = $this->record(['billables' => [$member], 'plan' => $plan, 'gateway' => $gateway]);
        Event::fake([SubscriptionResumed::class]);
        $this->conflictOn('tally_sequences', 1);

        app(PaymentConfirmer::class)->confirm($second, $by);

        Event::assertDispatchedTimes(SubscriptionResumed::class, 1);
    }

    public function test_a_plan_change_tried_again_happens_once(): void
    {
        $member = $this->member();
        $gateway = $this->gateway();
        $this->record(['billables' => [$member], 'gateway' => $gateway]);
        $subscription = $member->subscriptions()->sole();
        $to = $this->plan(['name' => 'Voice']);
        Event::fake([SubscriptionSwitched::class]);
        // The last write: everything before it is undone and done again.
        $conflict = $this->conflictOn('tally_subscriptions', 1, verb: 'update');

        $new = app(SubscriptionManager::class)->changePlan($subscription, $to);

        $this->assertSame(1, $conflict->seen);
        $this->assertSame(2, $member->subscriptions()->count());
        $this->assertTrue($new->refresh()->plan->is($to));
        Event::assertDispatchedTimes(SubscriptionSwitched::class, 1);
    }

    public function test_a_gateway_activation_tried_again_is_saved(): void
    {
        $gateway = $this->gateway(active: false);
        $conflict = $this->conflictOn('tally_gateway_instances', 2);

        app(GatewayActivation::class)->activate($gateway);

        $this->assertSame(2, $conflict->seen);
        $this->assertTrue($gateway->is_active);
        $this->assertTrue($gateway->refresh()->is_active);
    }

    public function test_a_void_that_never_gets_through_leaves_the_object_as_it_was(): void
    {
        $payment = $this->record();
        $conflict = $this->conflictOn('tally_coverage_periods', PHP_INT_MAX);

        try {
            app(PaymentVoider::class)->void($payment, 'Typed twice', null);
            $this->fail('It should give up.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Record has changed', $e->getMessage());
        }

        $this->assertSame(Transaction::TRIES, $conflict->seen);
        $this->assertSame(PaymentStatus::Confirmed, $payment->status);
        $this->assertSame(PaymentStatus::Confirmed, $payment->refresh()->status);
    }

    public function test_a_refund_is_recorded_after_a_conflict_and_the_provider_is_called_once(): void
    {
        $billing = Billing::fake();
        $payment = $this->pendingOnline($billing);
        $billing->send($billing->webhook($payment));
        Event::fake([PaymentRefunded::class]);
        // Only complete() writes to the periods, after the provider answered.
        $conflict = $this->conflictOn('tally_coverage_periods', 3);

        app(PaymentRefunder::class)->refund($payment->refresh(), null);

        $this->assertSame(3, $conflict->seen);
        $this->assertSame(PaymentStatus::Refunded, $payment->refresh()->status);
        // It fails when the provider was asked twice.
        $billing->assertRefunded($payment);
        Event::assertDispatchedTimes(PaymentRefunded::class, 1);
    }

    public function test_a_refund_that_cannot_be_recorded_is_flagged_even_after_a_conflict(): void
    {
        $billing = Billing::fake();
        $payment = $this->pendingOnline($billing);
        $billing->send($billing->webhook($payment));
        $this->conflictOn('tally_coverage_periods', Transaction::TRIES);
        $flag = $this->conflictOn('tally_payments.*meta', 1, verb: 'update');

        try {
            app(PaymentRefunder::class)->refund($payment->refresh(), null);
            $this->fail('It should report the refund as not recorded.');
        } catch (BillingException $e) {
            $this->assertSame(__('billing::billing.errors.refund_sent_not_recorded'), $e->getMessage());
        }

        $this->assertSame(1, $flag->seen);
        $this->assertSame(PaymentStatus::Refunding, $payment->refresh()->status);
        $this->assertNotNull(data_get($payment->meta, 'refund_accepted'));
        $billing->assertRefunded($payment);
    }

    public function test_an_amount_check_tried_again_is_logged_and_announced_once(): void
    {
        $billing = Billing::fake();
        $payment = $this->pendingOnline($billing);
        $billing->reports(900);
        Event::fake([PaymentAmountToCheck::class]);
        $log = Log::spy();
        $conflict = $this->conflictOn('tally_payments', 2, verb: 'update');

        $billing->send($billing->webhook($payment));

        $this->assertSame(2, $conflict->seen);
        $this->assertSame(PaymentStatus::AmountToCheck, $payment->refresh()->status);
        $log->shouldHaveReceived('warning')->once();
        Event::assertDispatchedTimes(PaymentAmountToCheck::class, 1);
    }

    public function test_reconcile_confirms_an_online_payment_whose_webhook_never_got_through(): void
    {
        $billing = Billing::fake();
        $payment = $this->pendingOnline($billing);
        $conflict = $this->conflictOn('tally_sequences', Transaction::TRIES);

        $this->assertSame(500, $billing->send($billing->webhook($payment))->getStatusCode());
        $this->assertSame(Transaction::TRIES, $conflict->seen);
        $this->assertSame(PaymentStatus::Pending, $payment->refresh()->status);
        $this->assertSame(0, CoveragePeriod::query()->count());

        // No second webhook.
        $this->travel(20)->minutes();
        $this->artisan('billing:reconcile-payments')->assertSuccessful();

        $this->assertSame(PaymentStatus::Confirmed, $payment->refresh()->status);
        $this->assertSame('RCT-2026-000001', $payment->receipt_number);
        $this->assertSame(1, CoveragePeriod::query()->count());
    }

    public function test_an_error_in_a_listener_after_the_commit_never_repeats_the_work(): void
    {
        $runs = 0;

        try {
            Transaction::run(DB::connection(), function () use (&$runs): void {
                $runs++;
                DB::afterCommit(fn () => throw new RuntimeException('Deadlock found when trying to get lock'));
            });
            $this->fail('The listener error should come out.');
        } catch (RuntimeException) {
            $this->assertSame(1, $runs);
        }
    }

    public function test_a_lock_timeout_and_other_errors_are_not_tried_again(): void
    {
        foreach (['Lock wait timeout exceeded; try restarting transaction', 'Something else'] as $message) {
            $runs = 0;

            try {
                Transaction::run(DB::connection(), function () use (&$runs, $message): void {
                    $runs++;
                    throw new RuntimeException($message);
                });
                $this->fail('The error should come out.');
            } catch (RuntimeException) {
                $this->assertSame(1, $runs, $message);
            }
        }
    }

    public function test_inside_an_apps_own_transaction_the_app_starts_again(): void
    {
        $conflict = $this->conflictOn('tally_sequences', 1);
        $runs = 0;

        DB::transaction(function () use (&$runs): void {
            $runs++;
            $this->record();
        }, attempts: 3);

        $this->assertSame([1, 2], [$conflict->seen, $runs]);
        $this->assertSame(1, Payment::query()->count());
    }
}
