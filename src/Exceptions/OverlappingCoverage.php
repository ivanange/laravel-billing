<?php

declare(strict_types=1);

namespace Ivanange\Billing\Exceptions;

/**
 * The new cover shares days with cover that already exists, or with itself.
 */
class OverlappingCoverage extends BillingException {}
