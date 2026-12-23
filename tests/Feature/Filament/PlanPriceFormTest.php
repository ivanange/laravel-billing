<?php

namespace Ivanange\Billing\Tests\Feature\Filament;

use Filament\Forms\Components\Repeater;
use Ivanange\Billing\Filament\Resources\Plans\Pages\CreatePlan;
use Ivanange\Billing\Models\Plan;
use Ivanange\Billing\Tests\FilamentTestCase;
use Livewire\Livewire;

class PlanPriceFormTest extends FilamentTestCase
{
    public function test_a_price_with_too_many_decimals_is_a_form_error(): void
    {
        $this->submit('15.555')->assertHasFormErrors(['prices.0.amount']);

        $this->assertSame(0, Plan::query()->count());
    }

    public function test_a_valid_price_is_saved_in_minor_units(): void
    {
        $this->submit('15.55')->assertHasNoFormErrors();

        $this->assertSame(1555, Plan::query()->sole()->prices()->sole()->amount);
    }

    private function submit(string $amount)
    {
        $undo = Repeater::fake();

        try {
            return Livewire::test(CreatePlan::class)
                ->fillForm([
                    'name' => 'Gold',
                    'currency' => 'GHS',
                    'grace_days' => 0,
                    'is_active' => true,
                    'prices' => [[
                        'label' => 'Monthly',
                        'kind' => 'duration',
                        'duration_count' => 1,
                        'duration_unit' => 'month',
                        'amount' => $amount,
                    ]],
                ])
                ->call('create');
        } finally {
            $undo();
        }
    }
}
