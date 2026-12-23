<?php

declare(strict_types=1);

namespace Ivanange\Billing\Tests\Fixtures;

use Illuminate\Http\Request;
use Ivanange\Billing\Contracts\ChargesOnce;
use Ivanange\Billing\Contracts\PaymentProvider;
use Ivanange\Billing\Contracts\ReceivesWebhooks;
use Ivanange\Billing\Data\ChargeResult;
use Ivanange\Billing\Data\PaymentIntent;
use Ivanange\Billing\Data\StartedCharge;
use Ivanange\Billing\Enums\ChargeStatus;
use Ivanange\Billing\Gateways\Providers\OfflineProvider;
use Ivanange\Billing\Models\GatewayInstance;
use RuntimeException;

/** An app's own driver that believes whatever its unsigned webhook says. */
final class UnsignedProvider implements ChargesOnce, PaymentProvider, ReceivesWebhooks
{
    /** What the provider answers when we ask; null: it is unreachable. */
    public static ?ChargeResult $answer = null;

    public static int $asked = 0;

    public static function key(): string
    {
        return 'unsigned';
    }

    public static function label(): string
    {
        return 'Unsigned';
    }

    public static function credentialFields(): array
    {
        return [];
    }

    public static function settingFields(): array
    {
        return [];
    }

    public static function methods(): array
    {
        return OfflineProvider::methods();
    }

    public function start(GatewayInstance $instance, PaymentIntent $intent): StartedCharge
    {
        throw new RuntimeException('Not used.');
    }

    public function verify(GatewayInstance $instance, string $reference): ChargeResult
    {
        self::$asked++;

        return self::$answer ?? throw new RuntimeException('Unreachable.');
    }

    public function parseWebhook(GatewayInstance $instance, Request $request): ChargeResult
    {
        return new ChargeResult(ChargeStatus::from($request->string('status')->toString()), $request->string('reference')->toString(), $request->integer('amount'), 'GHS');
    }
}
