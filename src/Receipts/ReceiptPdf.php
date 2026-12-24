<?php

declare(strict_types=1);

namespace Ivanange\Billing\Receipts;

use Dompdf\Dompdf;
use Ivanange\Billing\Contracts\ReceiptRenderer;

/** The renderer in use, or null when the app has none: receipts are then pages only. */
final class ReceiptPdf
{
    public static function renderer(): ?ReceiptRenderer
    {
        return self::available() ? app((string) config('billing.receipts.renderer')) : null;
    }

    public static function available(): bool
    {
        $renderer = config('billing.receipts.renderer');

        return is_string($renderer) && $renderer !== ''
            && ($renderer !== DompdfReceiptRenderer::class || class_exists(Dompdf::class));
    }
}
