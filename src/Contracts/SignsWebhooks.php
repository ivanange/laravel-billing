<?php

declare(strict_types=1);

namespace Ivanange\Billing\Contracts;

/**
 * A provider whose parseWebhook() refuses any webhook without a valid
 * signature. Without this, WebhookReceived says the webhook is not signed.
 */
interface SignsWebhooks extends ReceivesWebhooks {}
