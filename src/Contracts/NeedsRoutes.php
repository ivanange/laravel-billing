<?php

declare(strict_types=1);

namespace Ivanange\Billing\Contracts;

/**
 * A provider that puts one of the app's URLs in the checkout it sends. The
 * checkout is refused, before any payment is created, when a route is missing.
 */
interface NeedsRoutes
{
    /** @return list<string> route names */
    public static function requiredRoutes(): array;
}
