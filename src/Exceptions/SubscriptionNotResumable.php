<?php

declare(strict_types=1);

namespace Ivanange\Billing\Exceptions;

/**
 * The subscription is not cancelled, or the customer has since moved to
 * another plan that is still active.
 */
class SubscriptionNotResumable extends BillingException {}
