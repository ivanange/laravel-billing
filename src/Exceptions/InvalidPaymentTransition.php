<?php

declare(strict_types=1);

namespace Ivanange\Billing\Exceptions;

/**
 * The payment is not in a state that allows this change (e.g. voiding it twice).
 */
class InvalidPaymentTransition extends BillingException {}
