<?php

declare(strict_types=1);

namespace Ivanange\Billing\Receipts;

/** The seller's logo, embedded: a receipt loads nothing from elsewhere. */
final class ReceiptLogo
{
    private const int MAX_BYTES = 1_048_576;

    private const array TYPES = ['image/png', 'image/jpeg', 'image/gif', 'image/webp'];

    /** Null when none is set, or when it is not a small local picture. */
    public static function dataUri(): ?string
    {
        $path = config('billing.receipts.seller.logo');

        // "://" would let the setting name a remote address or a PHP wrapper.
        if (! is_string($path) || $path === '' || str_contains($path, '://') || ! is_file($path) || filesize($path) > self::MAX_BYTES) {
            return null;
        }

        $type = (@getimagesize($path) ?: [])['mime'] ?? null;

        return in_array($type, self::TYPES, true) ? "data:{$type};base64,".base64_encode((string) file_get_contents($path)) : null;
    }
}
