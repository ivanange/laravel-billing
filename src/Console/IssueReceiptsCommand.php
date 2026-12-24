<?php

declare(strict_types=1);

namespace Ivanange\Billing\Console;

use Illuminate\Console\Command;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Builder;
use Ivanange\Billing\Billing;
use Ivanange\Billing\Enums\PaymentStatus;
use Ivanange\Billing\Models\Payment;
use Ivanange\Billing\Receipts\ReceiptIssuer;
use Ivanange\Billing\Support\Transaction;

/**
 * For payments confirmed before receipts existed. Oldest first, one
 * transaction each, so it can be stopped and run again. Sends nothing.
 */
class IssueReceiptsCommand extends Command
{
    protected $signature = 'billing:issue-receipts';

    protected $description = 'Give a receipt to payments confirmed before receipts existed';

    public function handle(ReceiptIssuer $receipts, ConnectionInterface $db): int
    {
        $issued = 0;

        while (($ids = $this->without()->limit(200)->pluck('id'))->isNotEmpty()) {
            foreach ($ids as $id) {
                $issued += Transaction::run($db, function () use ($id, $receipts): int {
                    $payment = $this->without()->whereKey($id)->lockForUpdate()->first();

                    if ($payment === null) {
                        return 0;
                    }

                    $receipts->issue($payment);

                    return 1;
                });
            }
        }

        $this->info(__('billing::billing.console.receipts_issued', ['count' => $issued]));

        return self::SUCCESS;
    }

    /** @return Builder<Payment> */
    private function without(): Builder
    {
        return Billing::query('payment')
            ->whereNull('receipt_number')
            ->where('amount', '>', 0)
            ->whereIn('status', [PaymentStatus::Confirmed->value, PaymentStatus::Refunding->value, PaymentStatus::Refunded->value])
            ->orderByRaw('coalesce(confirmed_at, created_at)')
            ->orderBy('id');
    }
}
