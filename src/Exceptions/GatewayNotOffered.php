<?php

declare(strict_types=1);

namespace Ivanange\Billing\Exceptions;

/**
 * This gateway cannot take this payment: it is inactive, of the wrong kind,
 * or does not offer the method or the currency.
 */
class GatewayNotOffered extends BillingException {}
