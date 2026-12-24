<?php

declare(strict_types=1);

namespace Ivanange\Billing\Support;

use Illuminate\Support\Facades\Route;
use Ivanange\Billing\Exceptions\BillingException;

/** Route groups can be switched off, so a route is checked before it is used. */
final class Routes
{
    public const string PROOF = 'billing.payments.proof';

    public const string PAY = 'billing.pay.show';

    public const string PAY_RETURN = 'billing.pay.return';

    public const string RECEIPT = 'billing.receipts.show';

    public const string RECEIPT_PDF = 'billing.receipts.pdf';

    public const string WEBHOOKS = 'billing.webhooks';

    public static function exists(string $name): bool
    {
        return Route::has($name);
    }

    public static function assertExist(string ...$names): void
    {
        foreach ($names as $name) {
            if (! self::exists($name)) {
                throw BillingException::because('route_missing', ['route' => $name]);
            }
        }
    }
}
