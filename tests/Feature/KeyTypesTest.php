<?php

declare(strict_types=1);

namespace Ivanange\Billing\Tests\Feature;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Ivanange\Billing\Enums\PaymentStatus;
use Ivanange\Billing\Gateways\Providers\PaystackProvider;
use Ivanange\Billing\Models\Payment;
use Ivanange\Billing\Services\PayLinks;
use Ivanange\Billing\Services\PaymentConfirmer;
use Ivanange\Billing\Services\PaymentRefunder;
use Ivanange\Billing\Services\PaymentVoider;
use Ivanange\Billing\Tests\Fixtures\Member;
use Ivanange\Billing\Tests\Support\OnlineHelpers;
use Ivanange\Billing\Tests\TestCase;

/**
 * The full payment path with whatever keys the suite runs with: integers by
 * default, UUIDs or ULIDs with BILLING_TEST_KEYS.
 */
class KeyTypesTest extends TestCase
{
    use OnlineHelpers;

    public function test_an_offline_payment_is_recorded_confirmed_and_voided(): void
    {
        config(['billing.confirmation.second_person' => true]);
        $member = $this->member();
        [$maker, $checker] = [$this->user('Kofi'), $this->user('Abena')];

        $payment = $this->record(['billables' => [$member]], $maker);
        app(PaymentConfirmer::class)->confirm($payment, $checker);
        $this->assertTrue($member->isCovered());
        app(PaymentVoider::class)->void($payment->refresh(), 'mistake', $checker);

        $payment->refresh();
        $this->assertTrue($payment->payer->is($member));
        $this->assertTrue($payment->recorder->is($maker));
        $this->assertTrue($payment->confirmer->is($checker));
        $this->assertTrue($payment->voider->is($checker));
        $this->assertTrue($member->subscriptions->sole()->billable->is($member));
        $this->assertFalse($member->isCovered());
    }

    public function test_a_pay_link_a_webhook_and_a_refund(): void
    {
        $member = $this->member();
        $staff = $this->user();
        $price = $this->monthlyPrice();
        $gateway = $this->paystack(secret: 'sk_test_keys');
        Http::fake([
            'api.paystack.co/transaction/initialize' => $this->paystackInitialized(),
            'api.paystack.co/refund' => Http::response(['status' => true, 'message' => 'Refund has been queued for processing', 'data' => ['id' => 1, 'status' => 'pending']]),
        ]);

        $link = app(PayLinks::class)->make($member, $price->plan, $price);
        $this->get($link)->assertOk()->assertSee($member->name);
        $this->post($link, ['choice' => $gateway->id.':'.PaystackProvider::MOBILE_MONEY, 'email' => 'ama@example.test'])->assertRedirect();

        $payment = Payment::query()->sole();
        [$body, $signature] = $this->paystackWebhook('sk_test_keys', (string) $payment->reference);
        $this->call('POST', route('billing.webhooks', $gateway->id), server: ['HTTP_X_PAYSTACK_SIGNATURE' => $signature, 'CONTENT_TYPE' => 'application/json'], content: $body)->assertOk();
        $this->assertSame(PaymentStatus::Confirmed, $payment->refresh()->status);
        $this->assertTrue($member->isCovered());

        app(PaymentRefunder::class)->refund($payment, $staff);

        $this->assertSame(PaymentStatus::Refunded, $payment->refresh()->status);
        $this->assertTrue($payment->refunder->is($staff));
        $this->assertFalse($member->isCovered());
    }

    public function test_a_pay_link_naming_an_id_of_the_wrong_kind_is_404(): void
    {
        $price = $this->monthlyPrice();
        $wrong = Member::keyType() === 'int' ? [(string) Str::uuid7(), '1 or 1', '99999999999999999999'] : ['12', 'x', str_repeat('z', 300)];

        foreach ([...$wrong, ''] as $id) {
            $link = URL::temporarySignedRoute('billing.pay.show', now()->addDay(), [
                'billable' => (new Member)->getMorphClass(), 'id' => $id, 'plan' => $price->plan_id, 'price' => $price->id,
            ]);

            $this->get($link)->assertNotFound();
        }
    }

    public function test_a_webhook_address_with_an_impossible_number_is_404(): void
    {
        $this->postJson('/billing/webhooks/99999999999999999999')->assertNotFound();
    }
}
