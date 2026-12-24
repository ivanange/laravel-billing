<?php

declare(strict_types=1);

namespace Ivanange\Billing\Listeners;

use Illuminate\Support\Facades\Notification;
use Ivanange\Billing\Events\PaymentConfirmed;
use Ivanange\Billing\Notifications\PaymentReceiptNotification;

/** Only when the app turned it on, and the payer has an email address. */
class SendReceipt
{
    public function handle(PaymentConfirmed $event): void
    {
        $payment = $event->payment;

        if (! config('billing.receipts.notify_payer', false) || $payment->receipt_number === null) {
            return;
        }

        // The payment is confirmed already: a mail or queue failure is reported, never thrown.
        rescue(function () use ($payment): void {
            $payer = $payment->payer;

            if ($payer !== null && method_exists($payer, 'routeNotificationFor') && filled($payer->routeNotificationFor('mail'))) {
                Notification::send($payer, new PaymentReceiptNotification($payment));
            }
        });
    }
}
