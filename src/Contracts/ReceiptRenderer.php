<?php

declare(strict_types=1);

namespace Ivanange\Billing\Contracts;

use Ivanange\Billing\Models\Payment;

/** Turns the receipt of a payment into a PDF. Set yours in billing.receipts.renderer. */
interface ReceiptRenderer
{
    /** @return string the PDF file's contents */
    public function render(Payment $payment): string;
}
