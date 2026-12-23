<?php

declare(strict_types=1);

namespace Ivanange\Billing\Tests\Feature\Online;

use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Ivanange\Billing\Data\ChargeResult;
use Ivanange\Billing\Data\CheckoutRequest;
use Ivanange\Billing\Enums\ChargeStatus;
use Ivanange\Billing\Enums\FailureReason;
use Ivanange\Billing\Enums\PaymentStatus;
use Ivanange\Billing\Events\CoverageExtended;
use Ivanange\Billing\Events\PaymentAmountToCheck;
use Ivanange\Billing\Events\PaymentConfirmed;
use Ivanange\Billing\Events\PaymentFailed;
use Ivanange\Billing\Exceptions\BillingException;
use Ivanange\Billing\Exceptions\InvalidPaymentTransition;
use Ivanange\Billing\Gateways\ProviderRegistry;
use Ivanange\Billing\Gateways\Providers\PaystackProvider;
use Ivanange\Billing\Models\CoveragePeriod;
use Ivanange\Billing\Models\Payment;
use Ivanange\Billing\Models\PaymentAllocation;
use Ivanange\Billing\Services\AmountChecker;
use Ivanange\Billing\Services\OnlineCheckout;
use Ivanange\Billing\Services\OnlinePaymentSettler;
use Ivanange\Billing\Services\PayLinks;
use Ivanange\Billing\Services\PaymentRefunder;
use Ivanange\Billing\Services\PaymentVoider;
use Ivanange\Billing\Tests\Fixtures\Member;
use Ivanange\Billing\Tests\Fixtures\UnsignedProvider;
use Ivanange\Billing\Tests\Support\OnlineHelpers;
use Ivanange\Billing\Tests\TestCase;
use PHPUnit\Framework\Attributes\TestWith;

/** Payments the provider reports as paid with an amount we cannot accept by ourselves. */
class AmountCheckTest extends TestCase
{
    use OnlineHelpers;

    protected function setUp(): void
    {
        parent::setUp();

        UnsignedProvider::$answer = null;
        UnsignedProvider::$asked = 0;
    }

    private function answer(Payment $payment, ?int $amount, ?string $currency = 'GHS', ChargeStatus $status = ChargeStatus::Succeeded): ChargeResult
    {
        return new ChargeResult($status, (string) $payment->reference, $amount, $currency, 'ext-1');
    }

    private function settle(Payment $payment, ChargeResult $result): Payment
    {
        return app(OnlinePaymentSettler::class)->settle($payment, $result);
    }

    /** A payment of 15.00 the provider says was paid with this amount. */
    private function toCheck(?int $amount = 1400, ?string $currency = 'GHS', ?Member $member = null): Payment
    {
        $payment = $this->startCheckout($member);
        $this->settle($payment, $this->answer($payment, $amount, $currency));
        $this->assertSame(PaymentStatus::AmountToCheck, $payment->status);

        return $payment;
    }

    private function checker(): AmountChecker
    {
        return app(AmountChecker::class);
    }

    /** @param  callable(): mixed  $call */
    private function assertRefused(string $error, callable $call): void
    {
        try {
            $call();
        } catch (BillingException $e) {
            $this->assertSame(__('billing::billing.errors.'.$error, ['currency' => 'GHS']), $e->getMessage());

            return;
        }

        $this->fail("Expected the error [{$error}].");
    }

    public function test_opening_the_check_gives_no_cover_and_fires_its_own_event(): void
    {
        Event::fake([PaymentAmountToCheck::class, PaymentFailed::class, PaymentConfirmed::class]);

        $payment = $this->toCheck()->refresh();

        $this->assertSame(1500, $payment->amount, 'still what was asked for');
        $this->assertNull($payment->expected_amount);
        $this->assertSame(0, CoveragePeriod::query()->count());
        Event::assertDispatchedTimes(PaymentAmountToCheck::class, 1);
        Event::assertNotDispatched(PaymentFailed::class);
        Event::assertNotDispatched(PaymentConfirmed::class);
    }

    public function test_a_later_right_amount_confirms_and_a_later_failure_changes_nothing(): void
    {
        $payment = $this->toCheck(null);

        $this->settle($payment, $this->answer($payment, null, status: ChargeStatus::Failed));
        $this->assertSame(PaymentStatus::AmountToCheck, $payment->status);

        $this->settle($payment, $this->answer($payment, 1500));
        $this->assertSame(PaymentStatus::Confirmed, $payment->refresh()->status);
        $this->assertSame(1500, $payment->amount);
        $this->assertNull($payment->expected_amount);
        $this->assertArrayNotHasKey('amount_check', $payment->meta);
        $this->assertSame(1, CoveragePeriod::query()->count());
    }

    public function test_a_later_wrong_amount_updates_the_report_unless_it_cannot_be_read(): void
    {
        $payment = $this->toCheck(1400);

        $this->settle($payment, $this->answer($payment, 1450));
        $this->assertSame(1450, $payment->refresh()->reportedAmount());

        $this->settle($payment, $this->answer($payment, null));
        $this->assertSame(1450, $payment->refresh()->reportedAmount());
    }

    #[TestWith([FailureReason::Declined])]
    #[TestWith([FailureReason::Abandoned])]
    #[TestWith([FailureReason::Unverifiable])]
    public function test_a_payment_that_failed_for_another_reason_opens_the_check(FailureReason $reason): void
    {
        $payment = $this->startCheckout();
        app(OnlinePaymentSettler::class)->abandon($payment, $reason, ['provider_message' => 'x']);

        $this->settle($payment, $this->answer($payment, 1400));

        $this->assertSame(PaymentStatus::AmountToCheck, $payment->refresh()->status);
        $this->assertNull($payment->failure_reason);
        $this->assertNull($payment->failed_at);
        $this->assertArrayNotHasKey('failure', $payment->meta);
    }

    public function test_accepting_counts_what_was_received_and_gives_the_cover(): void
    {
        $member = $this->member();
        $payment = $this->toCheck(1400, member: $member);
        $staff = $this->user();
        Event::fake([PaymentConfirmed::class, CoverageExtended::class]);

        $this->checker()->accept($payment, $staff);

        $payment->refresh();
        $this->assertSame(PaymentStatus::Confirmed, $payment->status);
        $this->assertSame([1400, 1500], [$payment->amount, $payment->expected_amount]);
        $this->assertTrue($payment->confirmer->is($staff));
        $this->assertTrue($member->isCovered());
        $this->assertSame(1400, (int) Payment::query()->where('status', PaymentStatus::Confirmed->value)->sum('amount'));
        $this->assertSame(1400, (int) PaymentAllocation::query()->sum('amount'));
        $this->assertSame(1400, (int) CoveragePeriod::query()->sum('amount'));
        Event::assertDispatchedTimes(PaymentConfirmed::class, 1);
        Event::assertDispatchedTimes(CoverageExtended::class, 1);
    }

    public function test_two_people_accepting_from_their_own_screen_give_one_cover(): void
    {
        $payment = $this->toCheck();
        $first = Payment::query()->findOrFail($payment->id);
        $second = Payment::query()->findOrFail($payment->id);

        $this->checker()->accept($first, $this->user());
        try {
            $this->checker()->accept($second, $this->user('Abena'));
            $this->fail('The second one must be refused.');
        } catch (InvalidPaymentTransition) {
        }

        $this->assertSame(1, CoveragePeriod::query()->count());
        $this->assertSame([1400, 1500], [$payment->refresh()->amount, $payment->expected_amount]);
    }

    public function test_staff_cannot_change_an_amount_the_provider_gave(): void
    {
        $payment = $this->toCheck(1400);

        $this->assertRefused('amount_reported_by_provider', fn () => $this->checker()->accept($payment, $this->user(), 1500, 'GHS'));
        $this->assertSame(PaymentStatus::AmountToCheck, $payment->refresh()->status);
    }

    public function test_an_unreadable_amount_is_typed_with_its_currency(): void
    {
        $payment = $this->toCheck(null);
        $staff = $this->user();

        $this->assertRefused('amount_required', fn () => $this->checker()->accept($payment, $staff));
        $this->assertRefused('amount_required', fn () => $this->checker()->accept($payment, $staff, 0, 'GHS'));
        $this->assertRefused('amount_other_currency', fn () => $this->checker()->accept($payment, $staff, 1450));
        $this->assertRefused('amount_other_currency', fn () => $this->checker()->accept($payment, $staff, 1450, 'NGN'));
        $this->assertNull($payment->refresh()->recorded_by, 'a refused entry stores nothing');

        $this->checker()->accept($payment, $staff, 1450, 'GHS');

        $this->assertSame(PaymentStatus::Confirmed, $payment->refresh()->status);
        $this->assertSame([1450, 1500], [$payment->amount, $payment->expected_amount]);
        $this->assertTrue($payment->recorder->is($staff));
        $this->assertTrue($payment->confirmer->is($staff));
    }

    public function test_an_amount_without_a_currency_is_typed_too(): void
    {
        $payment = $this->toCheck(1500, null);

        $this->assertNull($payment->reportedAmount());
        $this->checker()->accept($payment, $this->user(), 1500, 'GHS');

        $this->assertSame(PaymentStatus::Confirmed, $payment->refresh()->status);
    }

    #[TestWith([1500])]
    #[TestWith([null])]
    public function test_another_currency_can_be_closed_but_never_accepted(?int $amount): void
    {
        $payment = $this->toCheck($amount, 'NGN');
        $staff = $this->user();

        $this->assertRefused('amount_other_currency', fn () => $this->checker()->accept($payment, $staff));
        $this->assertRefused('amount_other_currency', fn () => $this->checker()->accept($payment, $staff, 1500, 'GHS'));

        app(PaymentVoider::class)->void($payment, 'Refunded at the provider', $staff);

        $payment->refresh();
        $this->assertSame(PaymentStatus::Void, $payment->status);
        $this->assertSame('Refunded at the provider', $payment->void_reason);
        $this->assertTrue($payment->voider->is($staff));
        $this->assertSame(0, CoveragePeriod::query()->count());

        $this->settle($payment, $this->answer($payment, 1500));
        $this->assertSame(PaymentStatus::Void, $payment->refresh()->status, 'closed stays closed');
    }

    public function test_with_the_second_person_on_a_reported_amount_needs_one_known_person(): void
    {
        config(['billing.confirmation.second_person' => true]);
        $payment = $this->toCheck(1400);

        $this->assertRefused('confirmer_required', fn () => $this->checker()->accept($payment, null));
        $this->checker()->accept($payment, $this->user());

        $this->assertSame(PaymentStatus::Confirmed, $payment->refresh()->status);
    }

    public function test_with_the_second_person_on_whoever_typed_the_amount_cannot_accept_it(): void
    {
        config(['billing.confirmation.second_person' => true]);
        $payment = $this->toCheck(null);
        [$kofi, $abena] = [$this->user('Kofi'), $this->user('Abena')];

        $this->checker()->accept($payment, $kofi, 1450, 'GHS');
        $this->assertSame(PaymentStatus::AmountToCheck, $payment->refresh()->status);
        $this->assertRefused('self_accepted_amount', fn () => $this->checker()->accept($payment, $kofi));

        // Abena corrects it, so she is now the first person.
        $this->checker()->accept($payment, $abena, 1400, 'GHS');
        $this->assertRefused('self_accepted_amount', fn () => $this->checker()->accept($payment, $abena));
        $this->checker()->accept($payment, $kofi);

        $payment->refresh();
        $this->assertSame([PaymentStatus::Confirmed, 1400], [$payment->status, $payment->amount]);
        $this->assertTrue($payment->recorder->is($abena));
        $this->assertTrue($payment->confirmer->is($kofi));
    }

    public function test_the_providers_own_figure_replaces_a_typed_one(): void
    {
        config(['billing.confirmation.second_person' => true]);
        $payment = $this->toCheck(null);
        $this->checker()->accept($payment, $this->user(), 1450, 'GHS');

        $this->settle($payment, $this->answer($payment, 1400));

        $this->assertSame(1400, $payment->refresh()->receivedAmount());
        $this->assertNull($payment->recorded_by);
    }

    public function test_a_refund_sends_back_what_was_received(): void
    {
        $payment = $this->toCheck(1400);
        $this->checker()->accept($payment, $this->user());
        Http::fake(['api.paystack.co/refund' => Http::response(['status' => true, 'data' => ['id' => 1, 'status' => 'processed']])]);

        app(PaymentRefunder::class)->refund($payment->refresh(), $this->user('Abena'));

        // No amount: the provider sends back the whole charge, which is the 14.00 it took, never the 15.00 expected.
        Http::assertSent(fn (HttpRequest $request): bool => str_ends_with($request->url(), '/refund') && ! array_key_exists('amount', $request->data()));
        $this->assertSame([PaymentStatus::Refunded, 1400], [$payment->refresh()->status, $payment->amount]);
    }

    public function test_the_customer_is_offered_no_second_payment(): void
    {
        $member = $this->member();
        $price = $this->monthlyPrice();
        $gateway = $this->paystack();
        $url = app(PayLinks::class)->make($member, $price->plan, $price);
        $form = ['choice' => $gateway->id.':'.PaystackProvider::MOBILE_MONEY, 'email' => 'ama@example.test'];
        $payment = $this->startCheckout($member, $gateway, $price);
        $this->get($url)->assertSee('name="choice"', false);

        $this->settle($payment, $this->answer($payment, 1400));

        $this->get($url)->assertOk()->assertSee(__('billing::billing.pay.result.amount_to_check'))->assertDontSee('name="choice"', false);
        $sent = count(Http::recorded());
        $this->from($url)->post($url, $form)->assertRedirect($url)->assertSessionHasErrors(['choice' => __('billing::billing.errors.amount_being_checked')]);
        $this->assertCount($sent, Http::recorded(), 'nothing was sent to the provider');
        $this->assertSame(1, Payment::query()->count());

        // An app's own pay page goes through the same service.
        $this->assertRefused('amount_being_checked', fn () => app(OnlineCheckout::class)->start(
            new CheckoutRequest($member, $price->plan, $price, $gateway, PaystackProvider::MOBILE_MONEY, email: 'ama@example.test'),
        ));

        // Someone else, or another plan, can still pay.
        $this->startCheckout($this->member('Esi'), price: $price);
        $this->startCheckout($member, price: $this->monthlyPrice($this->plan(['name' => 'Other'])));
        $this->assertSame(3, Payment::query()->count());

        app(PaymentVoider::class)->void($payment, 'Refunded', null);
        $this->get($url)->assertSee('name="choice"', false);
    }

    public function test_an_old_failed_payment_moves_only_when_staff_ask(): void
    {
        $payment = $this->startCheckout();
        $payment->forceFill([
            'status' => PaymentStatus::Failed, 'failed_at' => now(), 'failure_reason' => FailureReason::AmountMismatch->value,
            'meta' => $payment->meta + ['failure' => ['reported' => ['amount' => 1400, 'currency' => 'GHS']]],
        ])->save();

        $this->settle($payment, $this->answer($payment, 1400));
        $this->assertSame(PaymentStatus::Failed, $payment->refresh()->status, 'a repeated webhook changes nothing');

        Http::fake(['api.paystack.co/transaction/verify/*' => Http::sequence()
            ->push(['status' => true, 'data' => ['status' => 'abandoned', 'reference' => $payment->reference, 'amount' => 1500, 'currency' => 'GHS', 'id' => 1]])
            ->push(['status' => true, 'data' => ['status' => 'success', 'reference' => $payment->reference, 'amount' => 1400, 'currency' => 'GHS', 'id' => 1]])]);

        $this->checker()->askAgain($payment);
        $this->assertSame(PaymentStatus::Failed, $payment->refresh()->status, 'no clear answer');

        $this->checker()->askAgain($payment);
        $this->assertSame(PaymentStatus::AmountToCheck, $payment->refresh()->status);
        $this->assertSame(1400, $payment->reportedAmount());

        $this->assertRefused('amount_not_to_check', fn () => $this->checker()->askAgain($payment));
    }

    private function unsignedPayment(): Payment
    {
        app(ProviderRegistry::class)->register(UnsignedProvider::class);
        $gateway = $this->gateway(['name' => 'Own driver', 'provider' => 'unsigned', 'enabled_methods' => ['cash']]);
        $payment = $this->startCheckout();
        $payment->forceFill(['gateway_instance_id' => $gateway->id])->save();

        return $payment->refresh();
    }

    private function sendUnsigned(Payment $payment, int $amount): void
    {
        $this->postJson(route('billing.webhooks', $payment->gateway_instance_id), [
            'status' => 'succeeded', 'reference' => $payment->reference, 'amount' => $amount,
        ])->assertOk();
    }

    public function test_an_unsigned_call_changes_nothing_when_the_provider_cannot_be_asked(): void
    {
        $payment = $this->unsignedPayment();

        $this->sendUnsigned($payment, 1);

        $this->assertSame(1, UnsignedProvider::$asked);
        $this->assertSame(PaymentStatus::Pending, $payment->refresh()->status);
    }

    public function test_only_the_providers_answer_counts_after_an_unsigned_call(): void
    {
        $payment = $this->unsignedPayment();
        UnsignedProvider::$answer = $this->answer($payment, 1400);

        $this->sendUnsigned($payment, 1);
        $this->assertSame(PaymentStatus::AmountToCheck, $payment->refresh()->status);
        $this->assertSame(1400, $payment->reportedAmount(), 'not the 0.01 the call claimed');

        // Known case: neither asked about again, nor confirmed by an unsigned call.
        $this->sendUnsigned($payment, 1);
        $this->sendUnsigned($payment, 1500);
        $this->assertSame(1, UnsignedProvider::$asked);
        $this->assertSame([PaymentStatus::AmountToCheck, 1400], [$payment->refresh()->status, $payment->reportedAmount()]);

        $this->checker()->accept($payment, $this->user());
        $this->sendUnsigned($payment, 1);
        $this->assertSame(1, UnsignedProvider::$asked, 'settled');
    }

    public function test_reconciliation_opens_the_check_and_counts_it(): void
    {
        $payment = $this->unsignedPayment();
        UnsignedProvider::$answer = $this->answer($payment, 1400);
        $this->travel(20)->minutes();

        $this->artisan('billing:reconcile-payments')->expectsOutputToContain('1 with an amount to check')->assertSuccessful();

        $this->assertSame(PaymentStatus::AmountToCheck, $payment->refresh()->status);
    }
}
