<?php

declare(strict_types=1);

namespace Ivanange\Billing\Testing\Concerns;

use Illuminate\Http\Request;
use Ivanange\Billing\Data\ChargeResult;
use Ivanange\Billing\Enums\ChargeStatus;
use Ivanange\Billing\Exceptions\InvalidWebhook;
use Ivanange\Billing\Models\GatewayInstance;

/** The signed webhooks of the fake providers. */
trait SignsFakeWebhooks
{
    public const string SIGNATURE_HEADER = 'x-fake-signature';

    public const string CHARGE_UPDATED = 'charge.updated';

    public function parseWebhook(GatewayInstance $instance, Request $request): ?ChargeResult
    {
        $secret = (string) data_get($instance->credentials, 'webhook_secret', '');
        $signature = (string) $request->header(self::SIGNATURE_HEADER, '');
        $body = $request->getContent();

        if ($secret === '' || $signature === '' || ! hash_equals(self::sign($body, $secret), $signature)) {
            throw InvalidWebhook::signature();
        }

        $payload = json_decode($body, true);

        if (! is_array($payload)) {
            throw InvalidWebhook::payload();
        }

        if (($payload['event'] ?? null) !== self::CHARGE_UPDATED) {
            return null;
        }

        $status = ChargeStatus::tryFrom((string) data_get($payload, 'data.status'));
        $reference = data_get($payload, 'data.reference');

        if ($status === null || ! is_string($reference)) {
            throw InvalidWebhook::payload();
        }

        return new ChargeResult(
            status: $status,
            reference: $reference,
            amount: (int) data_get($payload, 'data.amount'),
            currency: (string) data_get($payload, 'data.currency'),
            externalId: (string) data_get($payload, 'data.external_id'),
            message: data_get($payload, 'data.message'),
        );
    }

    public static function sign(string $body, #[\SensitiveParameter] string $secret): string
    {
        return hash_hmac('sha256', $body, $secret);
    }

    /** The webhook the provider would send for this result. */
    public static function webhook(GatewayInstance $gateway, ChargeResult $result): Request
    {
        $body = json_encode([
            'event' => self::CHARGE_UPDATED,
            'data' => [
                'reference' => $result->reference,
                'external_id' => $result->externalId,
                'status' => $result->status->value,
                'amount' => $result->amount,
                'currency' => $result->currency,
                'message' => $result->message,
            ],
        ], JSON_THROW_ON_ERROR);

        $secret = (string) data_get($gateway->credentials, 'webhook_secret', '');

        $request = Request::create(route('billing.webhooks', $gateway), 'POST', server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
        ], content: $body);
        $request->headers->set(self::SIGNATURE_HEADER, self::sign($body, $secret));

        return $request;
    }
}
