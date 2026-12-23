<?php

declare(strict_types=1);

namespace Ivanange\Billing\Support;

use Closure;
use InvalidArgumentException;
use NumberFormatter;

/**
 * Amounts are stored as integer minor units (pesewas, cents; whole francs
 * for XAF). This converts to and from what people type and read.
 */
final class Money
{
    private const ZERO_DECIMAL = ['BIF', 'CLP', 'DJF', 'GNF', 'ISK', 'JPY', 'KMF', 'KRW', 'PYG', 'RWF', 'UGX', 'VND', 'VUV', 'XAF', 'XOF', 'XPF'];

    private const THREE_DECIMAL = ['BHD', 'IQD', 'JOD', 'KWD', 'LYD', 'OMR', 'TND'];

    /** @var (Closure(int, string, ?string): string)|null */
    private static ?Closure $formatter = null;

    public static function decimals(string $currency): int
    {
        $currency = strtoupper($currency);

        return match (true) {
            in_array($currency, self::ZERO_DECIMAL, true) => 0,
            in_array($currency, self::THREE_DECIMAL, true) => 3,
            default => 2,
        };
    }

    /** Exact minor units. An amount that cannot be stored exactly is refused, never rounded. */
    public static function toMinor(string|int|float $major, string $currency): int
    {
        $minor = self::read($major, $currency);

        return is_int($minor) ? $minor : throw new InvalidArgumentException(match ($minor) {
            'negative_amount' => 'Amount cannot be negative.',
            'amount_too_large' => 'Amount is too large.',
            'amount_decimals' => "Amount has more decimals than {$currency} allows.",
            default => 'Amount must be digits, with a point for decimals.',
        });
    }

    /** Whether the amount can be stored exactly in this currency. */
    public static function fits(string|int|float $major, string $currency): bool
    {
        return is_int(self::read($major, $currency));
    }

    /** Why a typed amount is refused, translated for a form; null when it is fine. */
    public static function error(mixed $major, string $currency): ?string
    {
        $minor = is_string($major) || is_int($major) || is_float($major) ? self::read($major, $currency) : 'amount_format';

        return is_int($minor) ? null : __('billing::billing.errors.'.$minor, [
            'currency' => strtoupper($currency),
            'decimals' => self::decimals($currency),
        ]);
    }

    /**
     * Reads the amount as text, digit by digit: a float cannot hold every amount.
     *
     * @return int|string minor units, or the translation key of the error
     */
    private static function read(string|int|float $major, string $currency): int|string
    {
        // 15 digits is what a float holds reliably: 0.1 + 0.2 reads as 0.3.
        $text = is_float($major) ? sprintf('%.15H', $major) : trim((string) $major);
        $decimals = self::decimals($currency);

        if (preg_match('/^-[\d.,]+$/D', $text) === 1) {
            return 'negative_amount';
        }

        if (preg_match('/^(?=[.,]?\d)(\d*)(?:([.,])(\d*))?$/D', $text, $parts) !== 1) {
            return 'amount_format';
        }

        $separator = $parts[2] ?? '';
        $fraction = $parts[3] ?? '';

        // "12,50" is twelve and a half, but "1,250" may mean a thousand or one
        // and a quarter. So may "1.250", unless the currency has three decimals.
        if (strlen($fraction) === 3) {
            if ($separator === ',') {
                return 'amount_format';
            }

            if ($decimals < 3) {
                return 'amount_decimals';
            }
        }

        if (strlen(rtrim($fraction, '0')) > $decimals) {
            return 'amount_decimals';
        }

        $digits = ltrim($parts[1].str_pad(substr($fraction, 0, $decimals), $decimals, '0'), '0');
        $max = (string) PHP_INT_MAX;

        if (strlen($digits) > strlen($max) || (strlen($digits) === strlen($max) && strcmp($digits, $max) > 0)) {
            return 'amount_too_large';
        }

        return (int) $digits;
    }

    /** The exact amount as plain text, e.g. "10.50", to fill a form field. */
    public static function toDecimal(int $minor, string $currency): string
    {
        $decimals = self::decimals($currency);

        if ($decimals === 0) {
            return (string) $minor;
        }

        $digits = str_pad(ltrim((string) $minor, '-'), $decimals + 1, '0', STR_PAD_LEFT);

        return ($minor < 0 ? '-' : '').substr($digits, 0, -$decimals).'.'.substr($digits, -$decimals);
    }

    public static function toMajor(int $minor, string $currency): float
    {
        return $minor / (10 ** self::decimals($currency));
    }

    /**
     * Replace how amounts are displayed, on admin screens and pay pages alike.
     * Call it from a service provider; null restores the default.
     *
     * @param  (Closure(int $minor, string $currency, ?string $locale): string)|null  $formatter
     */
    public static function formatUsing(?Closure $formatter): void
    {
        self::$formatter = $formatter;
    }

    public static function format(int $minor, string $currency, ?string $locale = null): string
    {
        if (self::$formatter !== null) {
            return (self::$formatter)($minor, $currency, $locale);
        }

        $formatter = new NumberFormatter($locale ?? app()->getLocale(), NumberFormatter::CURRENCY);
        $formatter->setAttribute(NumberFormatter::FRACTION_DIGITS, self::decimals($currency));

        return (string) $formatter->formatCurrency(self::toMajor($minor, $currency), strtoupper($currency));
    }

    /**
     * Split $total into $parts integer shares; the remainder goes to the last.
     *
     * @return list<int>
     */
    public static function split(int $total, int $parts): array
    {
        if ($parts < 1) {
            return [];
        }

        $share = intdiv($total, $parts);
        $shares = array_fill(0, $parts, $share);
        $shares[$parts - 1] += $total - ($share * $parts);

        return $shares;
    }
}
