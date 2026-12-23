<?php

declare(strict_types=1);

namespace Ivanange\Billing\Tests\Feature\InPerson;

use Illuminate\Support\Facades\Event;
use InvalidArgumentException;
use Ivanange\Billing\Data\CheckoutRequest;
use Ivanange\Billing\Data\DeviceRequest;
use Ivanange\Billing\Enums\FailureReason;
use Ivanange\Billing\Enums\PaymentStatus;
use Ivanange\Billing\Events\CoverageExtended;
use Ivanange\Billing\Events\PaymentConfirmed;
use Ivanange\Billing\Exceptions\BillingException;
use Ivanange\Billing\Exceptions\GatewayError;
use Ivanange\Billing\Gateways\ProviderRegistry;
use Ivanange\Billing\Models\CoveragePeriod;
use Ivanange\Billing\Models\GatewayInstance;
use Ivanange\Billing\Models\Payment;
use Ivanange\Billing\Models\Subscription;
use Ivanange\Billing\Services\InPersonCheckout;
use Ivanange\Billing\Services\PayLinks;
use Ivanange\Billing\Services\PaymentRefunder;
use Ivanange\Billing\Services\SubscriptionManager;
use Ivanange\Billing\Testing\FakeInPersonProvider;
use Ivanange\Billing\Testing\FakeTerminal;
use Ivanange\Billing\Tests\Fixtures\NoCancelProvider;
use Ivanange\Billing\Tests\Support\OnlineHelpers;
use Ivanange\Billing\Tests\TestCase;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;

class InPersonFlowTest extends TestCase
{
    use OnlineHelpers;

    private FakeTerminal $terminal;

    private GatewayInstance $desk;

    protected function setUp(): void
    {
        parent::setUp();

        $this->terminal = FakeTerminal::install();
        $this->desk = $this->gateway([
            'name' => 'Front desk',
            'provider' => FakeInPersonProvider::key(),
            'credentials' => ['webhook_secret' => 'whsec_fake'],
            'enabled_methods' => [FakeInPersonProvider::CARD_PRESENT],
            'currencies' => ['GHS'],
        ]);
    }

    private function request(): CheckoutRequest
    {
        $price = $this->monthlyPrice();

        return new CheckoutRequest(
            billable: $this->member(),
            plan: $price->plan,
            price: $price,
            gateway: $this->desk,
            method: FakeInPersonProvider::CARD_PRESENT,
            email: 'ama@example.test',
        );
    }

    private function startPayment(): Payment
    {
        $this->checkout()->start($this->request(), 'device-1');

        return Payment::query()->latest('id')->firstOrFail();
    }

    private function checkout(): InPersonCheckout
    {
        return app(InPersonCheckout::class);
    }

    private function assertUnpaid(Payment $payment, PaymentStatus $status, ?FailureReason $reason = null): void
    {
        $payment->refresh();
        $this->assertSame($status, $payment->status);
        $this->assertSame($reason, $payment->failureReason());
        $this->assertSame(0, CoveragePeriod::query()->count());
    }

    private function assertPaidOnce(Payment $payment): void
    {
        $this->assertSame(PaymentStatus::Confirmed, $payment->refresh()->status);
        $this->assertSame(1, CoveragePeriod::query()->count());
    }

    public function test_starting_creates_a_pending_payment_known_to_the_terminal(): void
    {
        $started = $this->checkout()->start($this->request(), 'device-1');
        $payment = Payment::query()->sole();

        $this->assertSame($payment->reference, $started->reference);
        $this->assertSame($started->externalId, $payment->external_id);
        $this->assertTrue($payment->isInPerson());
        $this->assertUnpaid($payment, PaymentStatus::Pending);
    }

    public function test_a_plan_the_customer_left_cannot_be_charged(): void
    {
        $request = $this->request();
        config(['billing.gateways.one_active_per_provider' => false]);
        $this->record(['billables' => [$request->billable], 'plan' => $request->plan]);
        app(SubscriptionManager::class)->changePlan(Subscription::query()->sole(), $this->plan(['name' => 'Pro']));

        try {
            $this->checkout()->start($request, 'device-1');
            $this->fail('charged for a plan the customer left');
        } catch (BillingException $e) {
            $this->assertStringContainsString('Use Change plan', $e->getMessage());
        }

        $this->assertSame(1, Payment::query()->count(), 'only the recorded one');
    }

    public function test_an_approved_card_confirms_the_payment(): void
    {
        $payment = $this->startPayment();
        $this->terminal->approve($payment);

        $this->checkout()->refresh($payment);

        $this->assertPaidOnce($payment);
    }

    public function test_a_declined_card_can_be_tried_again_on_the_same_payment(): void
    {
        $payment = $this->startPayment();
        $this->terminal->decline($payment);
        $this->checkout()->refresh($payment);
        $this->assertUnpaid($payment, PaymentStatus::Failed, FailureReason::Declined);

        $this->terminal->approve($payment);
        $this->checkout()->refresh($payment);

        $this->assertPaidOnce($payment);
        $this->assertSame(1, Payment::query()->count());
    }

    public function test_a_timeout_leaves_the_payment_pending_until_the_outcome_is_known(): void
    {
        $payment = $this->startPayment();
        $this->terminal->timeOut($payment);
        $this->checkout()->refresh($payment);
        $this->assertUnpaid($payment, PaymentStatus::Pending);

        $this->terminal->approve($payment);
        $this->checkout()->refresh($payment);

        $this->assertPaidOnce($payment);
    }

    public function test_a_terminal_that_fails_to_start_fails_only_that_payment(): void
    {
        $this->terminal->failToStart('No reader.');

        try {
            $this->startPayment();
            $this->fail('The start should have failed.');
        } catch (GatewayError $e) {
            $this->assertStringNotContainsString('No reader.', $e->getMessage(), 'the provider message is not for the customer');
        }

        $this->assertUnpaid(Payment::query()->sole(), PaymentStatus::Failed, FailureReason::StartFailed);
        $this->assertSame(PaymentStatus::Pending, $this->startPayment()->status);
    }

    public function test_cancelling_closes_the_payment_on_both_sides(): void
    {
        $payment = $this->startPayment();

        $this->checkout()->cancel($payment);

        $this->assertUnpaid($payment, PaymentStatus::Failed, FailureReason::Cancelled);
        $this->expectException(LogicException::class);
        $this->terminal->approve($payment);
    }

    public function test_cancelling_a_charge_that_already_went_through_confirms_it(): void
    {
        $payment = $this->startPayment();
        $this->terminal->approve($payment);

        $this->checkout()->cancel($payment);

        $this->assertPaidOnce($payment);
    }

    public function test_cancelling_a_declined_payment_keeps_its_reason(): void
    {
        $payment = $this->startPayment();
        $this->terminal->decline($payment);
        $this->checkout()->refresh($payment);

        $this->checkout()->cancel($payment);

        $this->assertUnpaid($payment, PaymentStatus::Failed, FailureReason::Declined);
    }

    #[DataProvider('reasonsThatMayStillSucceed')]
    public function test_a_payment_we_gave_up_on_can_still_be_closed(FailureReason $reason): void
    {
        $payment = $this->startPayment();
        $payment->forceFill(['status' => PaymentStatus::Failed, 'failure_reason' => $reason->value])->save();

        $this->checkout()->cancel($payment);

        $this->assertUnpaid($payment, PaymentStatus::Failed, $reason);
        $this->expectException(LogicException::class);
        $this->terminal->approve($payment);
    }

    #[DataProvider('reasonsThatMayStillSucceed')]
    public function test_cancelling_a_payment_we_gave_up_on_confirms_it_if_it_was_charged(FailureReason $reason): void
    {
        $payment = $this->startPayment();
        $this->terminal->approve($payment);
        $payment->forceFill(['status' => PaymentStatus::Failed, 'failure_reason' => $reason->value])->save();

        $this->checkout()->cancel($payment);

        $this->assertPaidOnce($payment);
    }

    /** @return iterable<string, array{FailureReason}> */
    public static function reasonsThatMayStillSucceed(): iterable
    {
        foreach (FailureReason::mayStillSucceed() as $reason) {
            yield $reason->value => [$reason];
        }
    }

    public function test_a_finished_payment_cannot_be_cancelled(): void
    {
        $payment = $this->startPayment();
        $this->checkout()->cancel($payment);

        $this->expectExceptionMessage(__('billing::billing.errors.not_cancellable'));
        $this->checkout()->cancel($payment->refresh());
    }

    #[DataProvider('callsToTheProvider')]
    public function test_a_provider_that_does_not_answer_leaves_the_payment_pending(string $call): void
    {
        $payment = $this->startPayment();
        $this->terminal->failToAnswer();

        try {
            $this->checkout()->{$call}($payment);
            $this->fail("{$call}() should have failed.");
        } catch (GatewayError) {
            $this->assertUnpaid($payment, PaymentStatus::Pending);
        }

        $this->terminal->approve($payment);
        $this->checkout()->{$call}($payment);

        $this->assertPaidOnce($payment);
    }

    /** @return iterable<string, array{string}> */
    public static function callsToTheProvider(): iterable
    {
        yield 'refresh' => ['refresh'];
        yield 'cancel' => ['cancel'];
    }

    public function test_a_provider_that_cannot_cancel_is_refused(): void
    {
        app(ProviderRegistry::class)->register(NoCancelProvider::class);
        $this->desk = $this->gateway([
            'name' => 'No cancel',
            'provider' => NoCancelProvider::key(),
            'enabled_methods' => [FakeInPersonProvider::CARD_PRESENT],
            'currencies' => ['GHS'],
        ]);
        $payment = $this->startPayment();

        try {
            $this->checkout()->cancel($payment);
            $this->fail('The cancellation should have been refused.');
        } catch (BillingException $e) {
            $this->assertSame(__('billing::billing.errors.cannot_cancel_in_person'), $e->getMessage());
        }

        $this->assertUnpaid($payment, PaymentStatus::Pending);
    }

    #[DataProvider('unusableGateways')]
    public function test_an_unusable_gateway_does_not_prepare_a_device(bool $deleted): void
    {
        $deleted
            ? $this->desk->forceFill(['deleted_at' => now()])->save()
            : $this->desk->forceFill(['is_active' => false])->save();

        $this->expectExceptionMessage(__('billing::billing.errors.gateway_inactive'));
        $this->checkout()->openDevice($this->desk, new DeviceRequest);
    }

    /** @return iterable<string, array{bool}> */
    public static function unusableGateways(): iterable
    {
        yield 'inactive' => [false];
        yield 'deleted' => [true];
    }

    public function test_the_pay_link_page_does_not_offer_an_in_person_gateway(): void
    {
        $online = $this->paystack();
        $price = $this->monthlyPrice();
        $url = app(PayLinks::class)->make($this->member(), $price->plan, $price);

        $this->get($url)->assertOk()
            ->assertSee('value="'.$online->id.':', false)
            ->assertDontSee('Front desk')
            ->assertDontSee('value="'.$this->desk->id.':', false);

        $this->from($url)->post($url, ['choice' => $this->desk->id.':'.FakeInPersonProvider::CARD_PRESENT, 'email' => 'ama@example.test'])
            ->assertRedirect($url)
            ->assertSessionHasErrors('choice');
        $this->assertSame(0, Payment::query()->count());
    }

    public function test_a_wrong_amount_never_grants_coverage(): void
    {
        $payment = $this->startPayment();
        $this->terminal->approve($payment, amount: 1);

        $this->checkout()->refresh($payment);

        $this->assertUnpaid($payment, PaymentStatus::AmountToCheck, null);
    }

    public function test_a_wrong_currency_never_grants_coverage(): void
    {
        $payment = $this->startPayment();
        $this->terminal->approve($payment, currency: 'USD');

        $this->checkout()->refresh($payment);

        $this->assertUnpaid($payment, PaymentStatus::AmountToCheck, null);
    }

    public function test_a_duplicate_webhook_confirms_once(): void
    {
        $payment = $this->startPayment();
        $this->terminal->approve($payment);
        $webhook = $this->terminal->webhook($this->desk, $payment);
        Event::fake([PaymentConfirmed::class, CoverageExtended::class]);

        $this->assertSame(200, $this->terminal->send($webhook)->getStatusCode());
        $this->assertSame(200, $this->terminal->send($webhook)->getStatusCode());

        $this->assertPaidOnce($payment);
        Event::assertDispatchedTimes(PaymentConfirmed::class, 1);
        Event::assertDispatchedTimes(CoverageExtended::class, 1);
    }

    public function test_an_old_decline_arriving_after_the_approval_changes_nothing(): void
    {
        $payment = $this->startPayment();
        $this->terminal->decline($payment);
        $declined = $this->terminal->webhook($this->desk, $payment);
        $this->terminal->approve($payment);
        $approved = $this->terminal->webhook($this->desk, $payment);

        $this->terminal->send($approved);
        $this->assertSame(200, $this->terminal->send($declined)->getStatusCode());

        $this->assertPaidOnce($payment);
    }

    public function test_an_approval_arriving_after_we_gave_up_still_confirms(): void
    {
        $payment = $this->startPayment();
        $this->terminal->approve($payment);
        $late = $this->terminal->webhook($this->desk, $payment);
        $payment->forceFill(['status' => PaymentStatus::Failed, 'failure_reason' => FailureReason::Abandoned->value])->save();

        $this->terminal->send($late);

        $this->assertPaidOnce($payment);
    }

    public function test_a_forged_webhook_is_refused(): void
    {
        $payment = $this->startPayment();
        $this->terminal->approve($payment);
        $webhook = $this->terminal->webhook($this->desk, $payment);
        $webhook->headers->set(FakeInPersonProvider::SIGNATURE_HEADER, 'forged');

        $this->assertGreaterThanOrEqual(400, $this->terminal->send($webhook)->getStatusCode());

        $this->assertUnpaid($payment, PaymentStatus::Pending);
    }

    public function test_reconciliation_finds_an_approval_whose_webhook_was_lost(): void
    {
        $payment = $this->startPayment();
        $payment->forceFill(['created_at' => now()->subHour()])->save();
        $this->terminal->approve($payment);

        $this->artisan('billing:reconcile-payments')->assertSuccessful();

        $this->assertPaidOnce($payment);
    }

    public function test_an_in_person_payment_can_be_refunded(): void
    {
        $payment = $this->startPayment();
        $this->terminal->approve($payment);
        $this->checkout()->refresh($payment);

        app(PaymentRefunder::class)->refund($payment->refresh(), null);

        $this->assertSame(PaymentStatus::Refunded, $payment->refresh()->status);
    }

    public function test_the_fake_cannot_be_installed_outside_tests(): void
    {
        foreach (['production', 'local'] as $environment) {
            $this->app->detectEnvironment(fn (): string => $environment);

            try {
                FakeTerminal::install();
                $this->fail("The fake was installed in {$environment}.");
            } catch (InvalidArgumentException) {
                $this->assertSame($this->terminal, app(FakeTerminal::class));
            } finally {
                $this->app->detectEnvironment(fn (): string => 'testing');
            }
        }
    }
}
