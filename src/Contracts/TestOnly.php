<?php

declare(strict_types=1);

namespace Ivanange\Billing\Contracts;

/**
 * Marks a payment provider that never moves real money.
 *
 * The registry refuses it outside the "testing" environment.
 */
interface TestOnly {}
