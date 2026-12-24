<?php

declare(strict_types=1);

namespace Ivanange\Billing\Database\Factories;

use Ivanange\Billing\Gateways\GatewayActivation;
use Ivanange\Billing\Gateways\Providers\OfflineProvider;
use Ivanange\Billing\Models\GatewayInstance;

/** @extends BillingFactory<GatewayInstance> */
class GatewayInstanceFactory extends BillingFactory
{
    protected const string MODEL = 'gateway_instance';

    public function definition(): array
    {
        return [
            'name' => 'Cash office',
            'provider' => OfflineProvider::key(),
            'settings' => [],
            'enabled_methods' => [OfflineProvider::CASH, OfflineProvider::MOBILE_MONEY],
        ];
    }

    /** Offered for new payments. Any other gateway of this provider stops being offered. */
    public function active(): static
    {
        return $this->afterCreating(function (GatewayInstance $gateway): void {
            app(GatewayActivation::class)->activate($gateway);
        });
    }
}
