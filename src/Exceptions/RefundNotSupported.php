<?php

declare(strict_types=1);

namespace Ivanange\Billing\Exceptions;

/**
 * This gateway cannot send money back.
 */
class RefundNotSupported extends BillingException {}
