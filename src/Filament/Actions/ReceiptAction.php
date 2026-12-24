<?php

declare(strict_types=1);

namespace Ivanange\Billing\Filament\Actions;

use Filament\Actions\Action;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Ivanange\Billing\Models\Payment;
use Ivanange\Billing\Receipts\ReceiptLinks;
use Ivanange\Billing\Receipts\ReceiptPdf;
use Ivanange\Billing\Support\Routes;

/**
 * Opens the receipt or gives the payer's link. The links are made when the
 * window opens, after checking the right on this payment.
 */
class ReceiptAction extends Action
{
    public static function getDefaultName(): ?string
    {
        return 'receipt';
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this
            ->label(__('billing::billing.receipt.title'))
            ->icon(Heroicon::OutlinedDocumentText)
            ->color('gray')
            ->visible(fn (Payment $record): bool => $record->receipt_number !== null && Routes::exists(Routes::RECEIPT) && Gate::allows('billing.view', $record))
            ->modalHeading(fn (Payment $record): string => __('billing::billing.receipt.title').' '.$record->receipt_number)
            ->modalContent(function (Payment $record, ReceiptLinks $links): View {
                Gate::authorize('billing.view', $record);

                return view('billing::receipts.links', [
                    'open' => $links->forStaff($record),
                    'pdf' => ReceiptPdf::available() ? $links->forStaff($record, pdf: true) : null,
                    'payer' => $links->renew($record),
                    'until' => now()->addDays(ReceiptLinks::days())->isoFormat('LL'),
                ]);
            })
            ->modalSubmitAction(false);
    }
}
