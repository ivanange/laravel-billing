<?php

declare(strict_types=1);

namespace Ivanange\Billing\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Queue\SerializesModels;
use Ivanange\Billing\Models\Payment;
use Ivanange\Billing\Receipts\ReceiptLinks;

/** Emails the payer a link to the receipt, in their own language when the app knows it. */
class PaymentReceiptNotification extends Notification implements ShouldQueue
{
    use Queueable;
    use SerializesModels;

    public function __construct(public Payment $payment) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    /** Not when the queue ran so late that the link has ended. */
    public function shouldSend(object $notifiable, string $channel): bool
    {
        return app(ReceiptLinks::class)->make($this->payment) !== null;
    }

    public function toMail(object $notifiable): MailMessage
    {
        $seller = (string) data_get($this->payment->receipt, 'seller.name');

        return (new MailMessage)
            ->subject(__('billing::billing.receipt.mail.subject', ['number' => $this->payment->receipt_number, 'seller' => $seller]))
            ->line(__('billing::billing.receipt.mail.line', ['amount' => $this->payment->formattedAmount(), 'seller' => $seller]))
            ->action(__('billing::billing.receipt.mail.action'), (string) app(ReceiptLinks::class)->make($this->payment))
            ->line(__('billing::billing.receipt.mail.until', ['date' => $this->payment->receipt_issued_at?->addDays(ReceiptLinks::days())->isoFormat('LL')]));
    }
}
