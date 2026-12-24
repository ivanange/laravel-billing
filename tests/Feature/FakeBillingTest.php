<?php

declare(strict_types=1);

namespace Ivanange\Billing\Tests\Feature;

use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use InvalidArgumentException;
use Ivanange\Billing\Billing;
use Ivanange\Billing\Enums\PaymentStatus;
use Ivanange\Billing\Exceptions\GatewayError;
use Ivanange\Billing\Models\GatewayInstance;
use Ivanange\Billing\Models\Payment;
use Ivanange\Billing\Models\PlanPrice;
use Ivanange\Billing\Services\PayLinks;
use Ivanange\Billing\Services\PaymentRefunder;
use Ivanange\Billing\Testing\FakeBilling;
use Ivanange\Billing\Tests\Fixtures\Member;
use Ivanange\Billing\Tests\TestCase;
use PHPUnit\Framework\AssertionFailedError;

/** Uses the kit as an app would: through the pay page, never the provider. */
class FakeBillingTest extends TestCase
{
    private Member $customer;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        $this->customer = $this->member();
    }

    private function payOnline(): TestResponse
    {
        $price = PlanPrice::query()->first() ?? PlanPrice::factory()->create();
        $link = app(PayLinks::class)->make($this->customer, $price->plan, $price);

        return $this->followingRedirects()->post($link, ['choice' => app(FakeBilling::class)->choice()]);
    }

    private function payment(): Payment
    {
        return Billing::query('payment')->latest('id')->firstOrFail();
    }

    public function test_a_customer_pays_and_is_covered(): void
    {
        $billing = Billing::fake();
        $billing->assertNothingCharged();

        $this->payOnline()->assertOk()->assertSee('Open the receipt');

        $billing->assertCharged(1500, 'GHS');
        $this->assertTrue($this->customer->isCovered());
        Http::assertNothingSent();
    }

    public function test_a_declined_payment_can_be_tried_again(): void
    {
        $billing = Billing::fake()->declines();
        $this->payOnline()->assertOk();
        $billing->assertNothingCharged();
        $this->assertSame(PaymentStatus::Failed, $this->payment()->status);
        $this->assertFalse($this->customer->isCovered());

        $billing->succeeds();
        $this->payOnline();
        $this->assertTrue($this->customer->isCovered());
    }

    public function test_a_pending_payment_is_settled_by_a_webhook_once(): void
    {
        $billing = Billing::fake()->staysPending();
        $this->payOnline()->assertOk();
        $payment = $this->payment();
        $this->assertSame(PaymentStatus::Pending, $payment->status);

        $webhook = $billing->succeeds()->webhook($payment);
        $this->assertSame([200, 200], [$billing->send($webhook)->getStatusCode(), $billing->send($webhook)->getStatusCode()]);

        $this->assertSame(PaymentStatus::Confirmed, $payment->refresh()->status);
        $this->assertSame(1, $payment->coveragePeriods()->count());

        $webhook->headers->set('x-fake-signature', 'forged');
        $this->assertSame(401, $billing->send($webhook)->getStatusCode());
    }

    public function test_another_amount_is_left_for_staff_to_check(): void
    {
        $billing = Billing::fake()->reports(900);
        $this->payOnline()->assertOk();

        $this->assertSame(PaymentStatus::AmountToCheck, $this->payment()->status);
        $this->assertFalse($this->customer->isCovered());
        $billing->assertCharged(900, 'GHS');
    }

    public function test_refunds_are_accepted_or_refused(): void
    {
        $billing = Billing::fake()->failsRefund();
        $this->payOnline();
        $payment = $this->payment();

        try {
            app(PaymentRefunder::class)->refund($payment, null);
            $this->fail('The refund should be refused.');
        } catch (GatewayError) {
        }
        $this->assertSame(PaymentStatus::Confirmed, $payment->refresh()->status);

        $billing->failsRefund(false);
        app(PaymentRefunder::class)->refund($payment, null);

        $billing->assertRefunded($payment, 1500);
        $this->assertSame(PaymentStatus::Refunded, $payment->refresh()->status);
    }

    public function test_the_checks_fail_when_they_should(): void
    {
        $billing = Billing::fake();
        $this->payOnline();

        foreach ([
            fn () => $billing->assertCharged(1499, 'GHS'),
            fn () => $billing->assertCharged(1500, 'EUR'),
            fn () => $billing->assertNothingCharged(),
            fn () => $billing->assertRefunded($this->payment()),
        ] as $i => $check) {
            try {
                $check();
            } catch (AssertionFailedError) {
                continue;
            }

            $this->fail("Check {$i} passed.");
        }
    }

    public function test_it_is_refused_outside_tests(): void
    {
        Exceptions::fake();
        $billing = Billing::fake()->staysPending();
        $this->payOnline();
        $webhook = $billing->succeeds()->webhook($payment = $this->payment());

        foreach (['staging', 'production', 'local'] as $environment) {
            $this->app['env'] = $environment;

            try {
                Billing::fake();
                $this->fail("The fake was created in {$environment}.");
            } catch (InvalidArgumentException) {
            }

            $this->assertSame(404, $billing->send($webhook)->getStatusCode());
            $this->get(route('billing.pay.return', $payment->reference));
            $this->assertSame(PaymentStatus::Pending, $payment->refresh()->status);
        }

        $this->app['env'] = 'testing';
        $this->assertSame(1, GatewayInstance::query()->count());
    }
}
