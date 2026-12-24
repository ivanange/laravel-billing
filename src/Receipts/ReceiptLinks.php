<?php

declare(strict_types=1);

namespace Ivanange\Billing\Receipts;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Facades\URL;
use Ivanange\Billing\Models\Payment;
use Ivanange\Billing\Support\Routes;

/** Signed links that expire: the only way to open a receipt. */
class ReceiptLinks
{
    private const int STAFF_MINUTES = 5;

    /**
     * The payer's link. It ends a fixed time after the receipt was issued,
     * however often it is made; null once that has passed, or without a receipt.
     */
    public function make(Payment $payment): ?string
    {
        $ends = $payment->receipt_issued_at?->addDays(self::days());

        return $ends === null || $ends->isPast() ? null : $this->until($payment, $ends);
    }

    /**
     * A new full-length link, for staff to send on purpose. Check that the
     * user may see the payment first.
     */
    public function renew(Payment $payment): ?string
    {
        return $this->until($payment, CarbonImmutable::now()->addDays(self::days()));
    }

    /** For staff to open now. Check that the user may see the payment first. */
    public function forStaff(Payment $payment, bool $pdf = false): ?string
    {
        return $this->until($payment, CarbonImmutable::now()->addMinutes(self::STAFF_MINUTES), $pdf);
    }

    public function until(Payment $payment, DateTimeInterface $ends, bool $pdf = false): ?string
    {
        $route = $pdf ? Routes::RECEIPT_PDF : Routes::RECEIPT;

        return $payment->receipt_number === null || ! Routes::exists($route)
            ? null
            : URL::temporarySignedRoute($route, $ends, ['payment' => $payment->getKey()]);
    }

    public static function days(): int
    {
        return max(1, (int) config('billing.receipts.link_days', 30));
    }
}
