<?php

declare(strict_types=1);

namespace Ivanange\Billing\Gateways;

use Illuminate\Support\Collection;
use Ivanange\Billing\Billing;
use Ivanange\Billing\Models\GatewayInstance;

/**
 * What a person can choose from when paying: active instances and the
 * methods each one has enabled, filtered by currency.
 */
class GatewayCatalog
{
    /**
     * @param  class-string|null  $capability  only providers implementing it, e.g. ManualConfirmation::class
     * @return Collection<int, GatewayInstance>
     */
    public function instances(?string $currency = null, ?string $capability = null): Collection
    {
        return Billing::query('gateway_instance')
            ->active()
            ->orderBy('sort')
            ->orderBy('name')
            ->get()
            ->filter(fn (GatewayInstance $instance): bool => ($currency === null || $instance->supportsCurrency($currency))
                && $instance->offeredMethods() !== []
                && ($capability === null || $instance->gateway() instanceof $capability))
            ->values();
    }

    /**
     * @param  class-string|null  $capability
     * @return array<int, string> instance id => name
     */
    public function instanceOptions(?string $currency = null, ?string $capability = null): array
    {
        return $this->instances($currency, $capability)->mapWithKeys(fn (GatewayInstance $i): array => [$i->id => $i->name])->all();
    }

    /**
     * @return array<string, string> method key => label
     */
    public function methodOptions(GatewayInstance|int|null $instance): array
    {
        $instance = is_int($instance) ? Billing::query('gateway_instance')->active()->find($instance) : $instance;

        return collect($instance?->offeredMethods() ?? [])
            ->mapWithKeys(fn (PaymentMethod $m): array => [$m->key => $m->label()])
            ->all();
    }
}
