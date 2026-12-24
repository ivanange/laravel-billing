<?php

declare(strict_types=1);

namespace Ivanange\Billing\Receipts;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Log;
use Ivanange\Billing\Billing;

/**
 * Receipt numbers without a gap. The number is taken inside the transaction
 * that confirms the payment, and the series stays locked until it ends, so a
 * rollback gives the number back.
 */
class ReceiptNumberer
{
    public const string DEFAULT_FORMAT = 'RCT-{year}-{seq:6}';

    private const int MAX_LENGTH = 64;

    public function next(Connection $db, int $year): string
    {
        $format = $this->format();
        $key = str_contains($format, '{year}') ? "receipts:{$year}" : 'receipts';

        do {
            $number = $this->render($format, $year, $this->take($db, $key));
            // Only after a change of format can a number be taken already.
        } while (Billing::query('payment')->where('receipt_number', $number)->exists());

        return $number;
    }

    /**
     * One statement creates the series or moves it on, and locks it. Reading
     * first and inserting after would let two first payments of a year block
     * each other on MySQL.
     */
    private function take(Connection $db, string $key): int
    {
        $last = $db->getQueryGrammar()->wrap('tally_sequences.last');
        $db->table('tally_sequences')->upsert([['key' => $key, 'last' => 1]], ['key'], ['last' => $db->raw("{$last} + 1")]);

        return (int) $db->table('tally_sequences')->where('key', $key)->lockForUpdate()->value('last');
    }

    /** A wrong setting must not stop money from being confirmed: it is logged and the default is used. */
    private function format(): string
    {
        $format = config('billing.receipts.number_format', self::DEFAULT_FORMAT);

        if (is_string($format) && preg_match('/\{seq(:\d{1,2})?\}/', $format) === 1 && strlen($this->render($format, 9999, 1)) <= self::MAX_LENGTH - 10) {
            return $format;
        }

        Log::error('billing: receipts.number_format must contain {seq} and give at most '.(self::MAX_LENGTH - 10).' characters; the default is used', ['number_format' => $format]);

        return self::DEFAULT_FORMAT;
    }

    private function render(string $format, int $year, int $sequence): string
    {
        return (string) preg_replace_callback(
            '/\{seq(?::(\d{1,2}))?\}/',
            fn (array $match): string => str_pad((string) $sequence, (int) ($match[1] ?? 0), '0', STR_PAD_LEFT),
            str_replace('{year}', (string) $year, $format),
        );
    }
}
