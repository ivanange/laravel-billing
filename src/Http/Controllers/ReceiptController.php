<?php

declare(strict_types=1);

namespace Ivanange\Billing\Http\Controllers;

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Ivanange\Billing\Billing;
use Ivanange\Billing\Models\Payment;
use Ivanange\Billing\Receipts\ReceiptLinks;
use Ivanange\Billing\Receipts\ReceiptLogo;
use Ivanange\Billing\Receipts\ReceiptPdf;

/** Behind the "signed" middleware: the link is the permission. */
class ReceiptController
{
    public function show(Request $request, string $payment, ReceiptLinks $links): Response
    {
        $payment = $this->find($payment);
        // The PDF link ends when this page's link does.
        $ends = CarbonImmutable::createFromTimestamp((int) $request->query('expires'));

        return response(view('billing::receipts.show', [
            'payment' => $payment,
            'logo' => ReceiptLogo::dataUri(),
            'pdfUrl' => ReceiptPdf::available() ? $links->until($payment, $ends, pdf: true) : null,
        ]))->withHeaders(PayLinkController::PRIVATE_HEADERS);
    }

    public function pdf(string $payment): Response
    {
        $payment = $this->find($payment);
        $renderer = ReceiptPdf::renderer();
        abort_if($renderer === null, 404);

        $name = preg_replace('/[^A-Za-z0-9._-]+/', '-', (string) $payment->receipt_number);

        return response($renderer->render($payment))->withHeaders([
            ...PayLinkController::PRIVATE_HEADERS,
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => "inline; filename=\"{$name}.pdf\"",
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function find(string $payment): Payment
    {
        return Billing::query('payment')->whereNotNull('receipt_number')->findOrFail($payment);
    }
}
