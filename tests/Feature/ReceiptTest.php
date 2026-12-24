<?php

declare(strict_types=1);

namespace Ivanange\Billing\Tests\Feature;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use Ivanange\Billing\Data\ChargeResult;
use Ivanange\Billing\Enums\ChargeStatus;
use Ivanange\Billing\Enums\PaymentStatus;
use Ivanange\Billing\Gateways\Providers\OfflineProvider;
use Ivanange\Billing\Models\GatewayInstance;
use Ivanange\Billing\Models\Payment;
use Ivanange\Billing\Models\Plan;
use Ivanange\Billing\Models\Subscription;
use Ivanange\Billing\Notifications\PaymentReceiptNotification;
use Ivanange\Billing\Receipts\ReceiptLinks;
use Ivanange\Billing\Services\OnlinePaymentSettler;
use Ivanange\Billing\Services\PaymentConfirmer;
use Ivanange\Billing\Services\PaymentVoider;
use Ivanange\Billing\Services\SubscriptionManager;
use Ivanange\Billing\Tests\Fixtures\Member;
use Ivanange\Billing\Tests\Support\OnlineHelpers;
use Ivanange\Billing\Tests\TestCase;
use RuntimeException;

class ReceiptTest extends TestCase
{
    use OnlineHelpers;

    private ?GatewayInstance $cash = null;

    private ?Plan $plan = null;

    private function pay(array $overrides = []): Payment
    {
        return $this->record($overrides + ['plan' => $this->plan ??= $this->plan(), 'gateway' => $this->cash ??= $this->gateway()])->refresh();
    }

    private function links(): ReceiptLinks
    {
        return app(ReceiptLinks::class);
    }

    private function settle(Payment $payment): Payment
    {
        return app(OnlinePaymentSettler::class)->settle($payment, new ChargeResult(ChargeStatus::Succeeded, (string) $payment->reference, $payment->amount, 'GHS', 'x'))->refresh();
    }

    public function test_numbers_follow_each_other_and_restart_each_year(): void
    {
        $this->assertSame('RCT-2026-000001', $this->pay()->receipt_number);
        $this->assertSame('RCT-2026-000002', $this->pay()->receipt_number);

        CarbonImmutable::setTestNow('2027-01-01 00:00:01');
        $this->assertSame('RCT-2027-000001', $this->pay()->receipt_number);
    }

    public function test_free_cover_and_unconfirmed_payments_use_no_number(): void
    {
        $free = $this->pay(['method' => OfflineProvider::COMPLIMENTARY, 'amountPerBillable' => 0]);
        config(['billing.confirmation.second_person' => true]);
        $waiting = $this->pay();
        $this->assertSame([null, null], [$free->receipt_number, $waiting->receipt_number]);

        app(PaymentConfirmer::class)->confirm($waiting, $this->user());

        $this->assertSame('RCT-2026-000001', $waiting->refresh()->receipt_number);
    }

    public function test_a_confirmation_that_fails_gives_its_number_back(): void
    {
        $this->pay();

        try {
            DB::transaction(function (): void {
                $this->assertSame('RCT-2026-000002', $this->pay()->receipt_number);
                throw new RuntimeException('rolled back');
            });
        } catch (RuntimeException) {
        }

        $this->assertSame('RCT-2026-000002', $this->pay()->receipt_number);
    }

    public function test_a_format_without_the_year_never_restarts_and_a_wrong_one_falls_back(): void
    {
        config(['billing.receipts.number_format' => 'R{seq}']);
        $this->assertSame('R1', $this->pay()->receipt_number);
        CarbonImmutable::setTestNow('2027-02-01 09:00:00');
        $this->assertSame('R2', $this->pay()->receipt_number);

        config(['billing.receipts.number_format' => 'no-number']);
        $this->assertSame('RCT-2027-000001', $this->pay()->receipt_number, 'the money is still confirmed');
    }

    public function test_the_receipt_keeps_what_it_said(): void
    {
        config(['billing.receipts.seller' => ['name' => 'Weather Ltd', 'address' => "1 Main St\nAccra", 'tax_number' => 'GH-1']]);
        $member = $this->member('Ama Mensah');
        $payment = $this->pay(['billables' => [$member]]);
        config(['billing.receipts.seller.name' => 'Other Ltd']);
        $member->update(['name' => 'Someone Else']);
        $this->plan->update(['name' => 'Renamed']);
        app(SubscriptionManager::class)->cancelNow(Subscription::query()->sole());

        $this->get($this->links()->make($payment))
            ->assertOk()
            ->assertHeader('X-Robots-Tag', 'noindex')
            ->assertSee(['RCT-2026-000001', 'Weather Ltd', 'GH-1', 'Ama Mensah', 'Forecast SMS', 'March 10, 2026 to April 9, 2026'])
            ->assertDontSee('Other Ltd')->assertDontSee('Someone Else')->assertDontSee('Renamed');
        $this->assertStringContainsString('no-store', (string) $this->get($this->links()->make($payment))->headers->get('Cache-Control'));
    }

    public function test_a_void_payment_keeps_its_number_and_says_so(): void
    {
        $payment = $this->pay();
        app(PaymentVoider::class)->void($payment, 'Wrong person', $this->user());

        $this->get($this->links()->make($payment->refresh()))->assertOk()->assertSee('RCT-2026-000001')->assertSee('Void');
    }

    public function test_only_a_valid_link_opens_a_receipt(): void
    {
        $mine = $this->pay();
        $other = $this->pay();
        $link = (string) $this->links()->make($mine);
        $this->actingAs($this->user());

        $this->get(str_replace("receipts/{$mine->id}", "receipts/{$other->id}", $link))->assertForbidden();
        $this->get(route('billing.receipts.show', $other))->assertForbidden();
        $this->get(route('billing.receipts.pdf', $other))->assertForbidden();

        $staff = (string) $this->links()->forStaff($mine);
        $this->get($staff)->assertOk();
        CarbonImmutable::setTestNow(now()->addMinutes(6));
        $this->travelTo(now());
        $this->get($staff)->assertForbidden();
        $this->get($link)->assertOk();
    }

    public function test_a_payment_without_a_receipt_is_not_found(): void
    {
        config(['billing.confirmation.second_person' => true]);
        $payment = $this->pay();

        $this->assertNull($this->links()->make($payment));
        $this->assertNull($this->links()->forStaff($payment));
        $this->get(URL::temporarySignedRoute('billing.receipts.show', now()->addDay(), ['payment' => $payment->id]))->assertNotFound();
    }

    public function test_the_link_on_the_result_page_ends_thirty_days_after_the_receipt(): void
    {
        $payment = $this->settle($this->startCheckout());
        $page = fn (string $date) => tap(null, fn () => $this->travelTo(CarbonImmutable::parse($date)))
            ?? $this->get(route('billing.pay.return', $payment->reference))->assertOk();
        $ends = 'expires='.CarbonImmutable::parse('2026-04-09 09:00:00')->getTimestamp();

        $page('2026-03-10 10:00:00')->assertSee($ends)->assertSee('Open the receipt');
        $page('2026-03-30 09:00:00')->assertSee($ends);
        $page('2026-04-09 09:00:01')->assertDontSee('Open the receipt')->assertDontSee('receipts/');
    }

    public function test_a_payment_whose_customer_and_plan_were_deleted_still_gets_one(): void
    {
        $payment = $this->startCheckout();
        Member::query()->delete();
        Plan::query()->get()->each->forceDelete();

        $payment = $this->settle($payment);

        $this->assertSame([PaymentStatus::Confirmed, 'RCT-2026-000001'], [$payment->status, $payment->receipt_number]);
        $this->assertNull($payment->receipt['payer']);
        $this->get($this->links()->make($payment))->assertOk()->assertSee('1 month')->assertSee($payment->formattedAmount());
    }

    public function test_a_missing_customer_class_does_not_stop_a_confirmation(): void
    {
        Exceptions::fake();
        config(['billing.confirmation.second_person' => true]);
        $payment = $this->pay();
        DB::table('tally_payments')->update(['payer_type' => 'App\\Models\\Gone']);
        DB::table('tally_coverage_periods')->update(['billable_type' => 'App\\Models\\Gone']);

        app(PaymentConfirmer::class)->confirm($payment->refresh(), $this->user());

        $this->assertSame('RCT-2026-000001', $payment->refresh()->receipt_number);
        $this->assertNull($payment->receipt['lines'][0]['name']);
        $this->get($this->links()->make($payment))->assertOk();
    }

    public function test_a_customer_table_that_is_gone_does_not_stop_a_confirmation(): void
    {
        Exceptions::fake();
        config(['billing.confirmation.second_person' => true]);
        $payment = $this->pay();
        DB::table('tally_payments')->update(['payer_type' => TablelessMember::class]);

        app(PaymentConfirmer::class)->confirm($payment->refresh(), $this->user());

        $this->assertSame([PaymentStatus::Confirmed, 'RCT-2026-000001'], [$payment->refresh()->status, $payment->receipt_number]);
    }

    public function test_several_people_are_named_when_the_app_forbids_lazy_loading(): void
    {
        Model::preventLazyLoading();

        try {
            $payment = $this->pay(['billables' => [$this->member('Ama'), $this->member('Kofi')]]);
        } finally {
            Model::preventLazyLoading(false);
        }

        $this->assertSame(['Ama', 'Kofi'], array_column($payment->receipt['lines'], 'name'));
        $this->assertSame($payment->amount, array_sum(array_column($payment->receipt['lines'], 'amount')));
    }

    public function test_a_refunded_payment_says_when(): void
    {
        $payment = $this->pay();
        $payment->forceFill(['status' => PaymentStatus::Refunded, 'refunded_at' => '2026-03-12 10:00:00'])->save();

        $this->get($this->links()->make($payment))->assertSee('RCT-2026-000001')->assertSee('Refunded on March 12, 2026');
    }

    public function test_the_pdf_and_an_app_without_one(): void
    {
        $logo = tempnam(sys_get_temp_dir(), 'logo').'.png';
        imagepng(imagecreatetruecolor(20, 10), $logo);
        config(['billing.receipts.seller.logo' => $logo]);
        $payment = $this->pay();
        $pdf = (string) $this->links()->forStaff($payment, pdf: true);

        $response = $this->get($pdf)->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', (string) $response->getContent());
        $this->get($this->links()->make($payment))->assertSee('Download PDF')->assertSee('data:image/png;base64,', false);

        file_put_contents($logo, '<svg onload="alert(1)"></svg>');
        config(['billing.receipts.renderer' => null]);
        $this->get($pdf)->assertNotFound();
        $this->get($this->links()->make($payment))->assertOk()->assertDontSee('Download PDF')->assertDontSee('data:image', false);
        unlink($logo);
    }

    public function test_html_in_a_name_is_shown_as_text(): void
    {
        $payment = $this->pay(['billables' => [$this->member('<script>x</script>')]]);

        $this->get($this->links()->make($payment))->assertDontSee('<script>x</script>', false)->assertSee('<script>x</script>');
    }

    public function test_the_payer_is_emailed_only_when_turned_on_and_reachable(): void
    {
        Notification::fake();
        $reachable = MailableMember::query()->create(['name' => 'Esi']);
        $this->pay(['payer' => $reachable]);
        Notification::assertNothingSent();

        config(['billing.receipts.notify_payer' => true]);
        $this->pay();
        Notification::assertNothingSent();

        $payment = $this->pay(['payer' => $reachable]);
        Notification::assertSentTo($reachable, PaymentReceiptNotification::class, function (PaymentReceiptNotification $n) use ($payment, $reachable): bool {
            $mail = $n->toMail($reachable);

            return $mail->actionUrl === $this->links()->make($payment) && str_contains($mail->subject, (string) $payment->receipt_number);
        });
    }

    public function test_a_mail_failure_leaves_the_payment_confirmed(): void
    {
        Exceptions::fake();
        config(['billing.receipts.notify_payer' => true, 'queue.default' => 'sync', 'mail.default' => 'none-such']);
        Mail::purge();

        $payment = $this->pay(['payer' => MailableMember::query()->create(['name' => 'Esi'])]);

        $this->assertSame(PaymentStatus::Confirmed, $payment->status);
        Exceptions::assertReportedCount(1);
    }

    public function test_the_command_numbers_earlier_payments_in_order_once_and_sends_nothing(): void
    {
        Notification::fake();
        config(['billing.receipts.notify_payer' => true]);
        $old = [];
        foreach (['2026-02-01', '2025-12-31', '2025-06-01'] as $day) {
            $old[$day] = $this->pay(['payer' => MailableMember::query()->create(['name' => $day])]);
            $old[$day]->forceFill(['confirmed_at' => $day.' 12:00:00', 'receipt_number' => null, 'receipt_issued_at' => null, 'receipt' => null])->save();
        }
        $void = $this->pay();
        $void->forceFill(['receipt_number' => null, 'status' => PaymentStatus::Void])->save();
        DB::table('tally_sequences')->delete();
        Notification::fake();

        $this->artisan('billing:issue-receipts')->expectsOutput('Receipts issued: 3.')->assertSuccessful();
        $this->artisan('billing:issue-receipts')->expectsOutput('Receipts issued: 0.')->assertSuccessful();

        $this->assertSame(
            ['2026-02-01' => 'RCT-2026-000001', '2025-12-31' => 'RCT-2025-000002', '2025-06-01' => 'RCT-2025-000001'],
            array_map(fn (Payment $p): ?string => $p->refresh()->receipt_number, $old),
        );
        $this->assertNull($void->refresh()->receipt_number);
        Notification::assertNothingSent();
    }
}

class TablelessMember extends Member
{
    protected $table = 'dropped_members';
}

class MailableMember extends Member
{
    use Notifiable;

    protected $table = 'members';

    public function routeNotificationForMail(): string
    {
        return 'esi@example.test';
    }
}
