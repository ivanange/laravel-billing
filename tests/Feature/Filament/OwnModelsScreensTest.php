<?php

declare(strict_types=1);

namespace Ivanange\Billing\Tests\Feature\Filament;

use Ivanange\Billing\Billing;
use Ivanange\Billing\Filament\Resources\Calendars\BillingCalendarResource;
use Ivanange\Billing\Filament\Resources\GatewayInstances\GatewayInstanceResource;
use Ivanange\Billing\Filament\Resources\Payments\Pages\ListPayments;
use Ivanange\Billing\Filament\Resources\Payments\PaymentResource;
use Ivanange\Billing\Filament\Resources\Plans\PlanResource;
use Ivanange\Billing\Filament\Resources\Subscriptions\SubscriptionResource;
use Ivanange\Billing\Tests\FilamentTestCase;
use Ivanange\Billing\Tests\Fixtures\Models\ClubModels;
use Ivanange\Billing\Tests\Fixtures\Models\ClubPayment;
use Livewire\Livewire;

class OwnModelsScreensTest extends FilamentTestCase
{
    public function test_admin_screens_use_the_apps_classes(): void
    {
        config(['billing.models' => ClubModels::ALL]);
        $this->record();

        $resources = [
            'payment' => PaymentResource::class, 'subscription' => SubscriptionResource::class, 'plan' => PlanResource::class,
            'gateway_instance' => GatewayInstanceResource::class, 'calendar' => BillingCalendarResource::class,
        ];
        foreach ($resources as $name => $resource) {
            $this->assertSame(ClubModels::ALL[$name], $resource::getModel());
        }

        $records = Livewire::test(ListPayments::class)->instance()->getTableRecords();
        $this->assertInstanceOf(ClubPayment::class, $records->first());
        $this->assertTrue($records->first()->is(Billing::query('payment')->sole()));
    }
}
