<?php

declare(strict_types=1);

namespace Ivanange\Billing\Tests\Feature;

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;
use Ivanange\Billing\Billing;
use Ivanange\Billing\Events\CoverageExpiring;
use Ivanange\Billing\Events\PaymentConfirmed;
use Ivanange\Billing\Models\Payment;
use Ivanange\Billing\Models\Plan;
use Ivanange\Billing\Tests\Fixtures\Member;
use Ivanange\Billing\Tests\Fixtures\Models\ClubBillingCalendar;
use Ivanange\Billing\Tests\Fixtures\Models\ClubCalendarPeriod;
use Ivanange\Billing\Tests\Fixtures\Models\ClubCoveragePeriod;
use Ivanange\Billing\Tests\Fixtures\Models\ClubGatewayInstance;
use Ivanange\Billing\Tests\Fixtures\Models\ClubModels;
use Ivanange\Billing\Tests\Fixtures\Models\ClubPayment;
use Ivanange\Billing\Tests\Fixtures\Models\ClubPaymentAllocation;
use Ivanange\Billing\Tests\Fixtures\Models\ClubPlan;
use Ivanange\Billing\Tests\Fixtures\Models\ClubPlanPrice;
use Ivanange\Billing\Tests\Fixtures\Models\ClubSubscription;
use Ivanange\Billing\Tests\TestCase;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

class OwnModelsTest extends TestCase
{
    private function useClubModels(): void
    {
        config(['billing.models' => ClubModels::ALL]);
    }

    public function test_recording_a_payment_uses_the_apps_classes_and_every_relation_returns_them(): void
    {
        $this->useClubModels();
        Event::fake([PaymentConfirmed::class]);
        $member = $this->member();

        $payment = $this->record(['billables' => [$member]]);

        $this->assertInstanceOf(ClubPayment::class, $payment);
        Event::assertDispatched(fn (PaymentConfirmed $e): bool => $e->payment instanceof ClubPayment);

        $payment = Billing::query('payment')->sole();
        $period = $payment->coveragePeriods->sole();
        $allocation = $payment->allocations->sole();
        $subscription = $member->subscriptions->sole();

        $this->assertInstanceOf(ClubGatewayInstance::class, $payment->gatewayInstance);
        $this->assertInstanceOf(ClubPayment::class, $payment->gatewayInstance->payments->sole());
        $this->assertInstanceOf(ClubCoveragePeriod::class, $period);
        $this->assertInstanceOf(ClubPayment::class, $period->payments->sole());
        $this->assertInstanceOf(ClubPaymentAllocation::class, $allocation);
        $this->assertInstanceOf(ClubPaymentAllocation::class, $period->allocations->sole());
        $this->assertInstanceOf(ClubPayment::class, $allocation->payment);
        $this->assertInstanceOf(ClubCoveragePeriod::class, $allocation->coveragePeriod);
        $this->assertInstanceOf(ClubSubscription::class, $subscription);
        $this->assertInstanceOf(ClubSubscription::class, $period->subscription);
        $this->assertInstanceOf(ClubCoveragePeriod::class, $subscription->coveragePeriods->sole());
        $this->assertInstanceOf(ClubCoveragePeriod::class, $member->coveragePeriods->sole());
        $this->assertInstanceOf(ClubPlan::class, $subscription->plan);
        $this->assertInstanceOf(ClubSubscription::class, $subscription->plan->subscriptions->sole());
        $this->assertTrue($member->isCovered(plan: $subscription->plan));
    }

    public function test_prices_and_calendars_are_related_through_the_apps_classes(): void
    {
        $this->useClubModels();
        $calendar = Billing::query('calendar')->create(['name' => 'School year']);
        $calendar->periods()->create(['label' => 'Term 1', 'starts_on' => '2026-01-05', 'ends_on' => '2026-04-03']);
        $plan = Billing::query('plan')->create(['name' => 'School', 'currency' => 'GHS']);
        $plan->prices()->create(['label' => 'Terms', 'calendar_id' => $calendar->id, 'amount' => 500]);

        $price = $plan->refresh()->prices->sole();

        $this->assertInstanceOf(ClubPlanPrice::class, $price);
        $this->assertInstanceOf(ClubPlan::class, $price->plan);
        $this->assertInstanceOf(ClubBillingCalendar::class, $price->calendar);
        $this->assertInstanceOf(ClubCalendarPeriod::class, $calendar->periods->sole());
        $this->assertInstanceOf(ClubBillingCalendar::class, $calendar->periods->sole()->calendar);
    }

    public function test_commands_announce_the_apps_classes(): void
    {
        $this->useClubModels();
        $this->record();
        Event::fake([CoverageExpiring::class]);

        $this->travelTo(Billing::query('subscription')->sole()->paid_until);
        $this->artisan('billing:check-coverage')->assertSuccessful();

        Event::assertDispatched(fn (CoverageExpiring $e): bool => $e->subscription instanceof ClubSubscription);
    }

    public function test_the_proof_route_authorizes_the_apps_class(): void
    {
        $this->useClubModels();
        $payment = $this->record();
        $seen = null;
        Gate::define('billing.view', function ($user, $subject) use (&$seen): bool {
            $seen = $subject;

            return false;
        });

        $this->actingAs($this->user())->get(route('billing.payments.proof', $payment))->assertForbidden();

        $this->assertInstanceOf(ClubPayment::class, $seen);
        $this->get(route('billing.payments.proof', 999))->assertNotFound();
    }

    public function test_a_model_left_out_keeps_the_packages_class(): void
    {
        config(['billing.models' => ['payment' => ClubPayment::class]]);

        $this->assertSame(ClubPayment::class, Billing::model('payment'));
        $this->assertSame(Plan::class, Billing::model('plan'));

        config(['billing.models' => null]);
        $this->assertSame(Payment::class, Billing::model('payment'));
    }

    #[DataProvider('unsuitable')]
    public function test_an_unsuitable_class_is_refused_by_config_key(mixed $class): void
    {
        config(['billing.models.payment' => $class]);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('billing.models.payment');
        Billing::query('payment');
    }

    /** @return iterable<string, array{mixed}> */
    public static function unsuitable(): iterable
    {
        yield 'another model' => [Member::class];
        yield 'another billing model' => [ClubPlan::class];
        yield 'a missing class' => ['App\\Models\\Nope'];
        yield 'not a class name' => [['x']];
    }

    public function test_an_unknown_name_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Billing::model('invoice');
    }

    public function test_the_whole_suite_can_run_with_the_apps_models(): void
    {
        if (! env('BILLING_TEST_OWN_MODELS')) {
            $this->assertSame(Payment::class, Billing::model('payment'));

            return;
        }

        foreach (ClubModels::ALL as $name => $class) {
            $this->assertInstanceOf($class, Billing::query($name)->getModel());
        }
    }

    /**
     * Naming a model class in code skips the app's replacement. Type hints,
     * imports and instanceof are fine: the app's class extends ours.
     */
    public function test_the_package_never_names_a_model_class_directly(): void
    {
        $models = 'Subscription|Payment|Plan|PlanPrice|CoveragePeriod|PaymentAllocation|GatewayInstance|BillingCalendar|CalendarPeriod';
        $found = [];

        foreach (['src', 'routes', 'resources/views'] as $folder) {
            $root = dirname(__DIR__, 2).'/';

            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.$folder, RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
                if ($file->getPathname() === $root.'src/Billing.php') {
                    continue;
                }

                $code = (string) preg_replace('#/\*.*?\*/|//[^\n]*#s', '', (string) file_get_contents($file->getPathname()));

                if (preg_match_all("/(?<!\\w)(?:new\\s+\\\\?(?:[\\w\\\\]+\\\\)?(?:{$models})\\b|(?:{$models})::)/", $code, $matches) > 0) {
                    $found[substr($file->getPathname(), strlen($root))] = $matches[0];
                }
            }
        }

        $this->assertSame([], $found, 'Use Billing::model() or Billing::query() instead.');
    }
}
