<?php

declare(strict_types=1);

namespace Ivanange\Billing\Gateways;

use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Database\ConnectionInterface;
use Ivanange\Billing\Billing;
use Ivanange\Billing\Events\GatewayActivated;
use Ivanange\Billing\Exceptions\BillingException;
use Ivanange\Billing\Models\GatewayInstance;
use Ivanange\Billing\Services\Concerns\DispatchesAfterCommit;
use Ivanange\Billing\Support\Transaction;

/**
 * Switches which instance of a provider is offered for new payments. This
 * is an explicit action, not a save hook, and never touches existing
 * payments or subscriptions (they keep their own instance id).
 */
class GatewayActivation
{
    use DispatchesAfterCommit;

    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly Config $config,
    ) {}

    public function activate(GatewayInstance $instance): void
    {
        if ($instance->trashed()) {
            throw BillingException::because('instance_deleted');
        }

        $saved = Transaction::run($this->db, function () use ($instance): GatewayInstance {
            if ($this->config->get('billing.gateways.one_active_per_provider', true)) {
                Billing::query('gateway_instance')
                    ->where('provider', $instance->provider)
                    ->whereKeyNot($instance->getKey())
                    ->where('is_active', true)
                    ->update(['is_active' => false]);
            }

            // A copy: once saved, the object itself would have nothing left to save on a second try.
            $copy = clone $instance;
            $copy->forceFill(['is_active' => true])->save();

            return $copy;
        });

        $instance->setRawAttributes($saved->getAttributes(), true);

        $this->afterCommit(fn () => event(new GatewayActivated($instance)));
    }

    public function deactivate(GatewayInstance $instance): void
    {
        $instance->forceFill(['is_active' => false])->save();
    }
}
