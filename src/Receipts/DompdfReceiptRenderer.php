<?php

declare(strict_types=1);

namespace Ivanange\Billing\Receipts;

use Dompdf\Dompdf;
use Dompdf\Options;
use Ivanange\Billing\Contracts\ReceiptRenderer;
use Ivanange\Billing\Models\Payment;

/** Needs dompdf/dompdf. Reads no remote file, and no local one outside the package's views. */
class DompdfReceiptRenderer implements ReceiptRenderer
{
    public function render(Payment $payment): string
    {
        $options = new Options;
        $options->setIsRemoteEnabled(false);
        $options->setIsPhpEnabled(false);
        $options->setIsJavascriptEnabled(false);
        $options->setChroot([dirname(__DIR__, 2).'/resources/views']);
        // Has accents and most currency signs, unlike the PDF built-in fonts.
        $options->setDefaultFont('DejaVu Sans');

        $pdf = new Dompdf($options);
        $pdf->setPaper('A4');
        $pdf->loadHtml(view('billing::receipts.show', ['payment' => $payment, 'logo' => ReceiptLogo::dataUri(), 'pdfUrl' => null])->render(), 'UTF-8');
        $pdf->render();

        return (string) $pdf->output();
    }
}
