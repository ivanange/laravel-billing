<?php

declare(strict_types=1);

namespace Ivanange\Billing\Tests\Unit;

use Carbon\CarbonImmutable;
use InvalidArgumentException;
use Ivanange\Billing\Enums\DurationUnit;
use Ivanange\Billing\Periods\RangeTerm;
use Ivanange\Billing\Support\Money;
use PHPUnit\Framework\TestCase;

class MoneyAndPeriodsTest extends TestCase
{
    public function test_minor_units_follow_the_currency(): void
    {
        $this->assertSame(1050, Money::toMinor('10.50', 'GHS'));
        $this->assertSame(2000, Money::toMinor(2000, 'XAF'));
        $this->assertSame(1234, Money::toMinor('1.234', 'KWD'));
        $this->assertSame(10.5, Money::toMajor(1050, 'ghs'));
        $this->assertSame([3, 3, 4], Money::split(10, 3));
        $this->assertSame([], Money::split(10, 0));
    }

    public function test_negative_or_non_numeric_amounts_are_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Money::toMinor('-1', 'GHS');
    }

    public function test_an_amount_the_currency_cannot_hold_is_rejected_not_rounded(): void
    {
        $this->assertSame(1050, Money::toMinor('10.50', 'GHS'));
        $this->assertSame(1999, Money::toMinor(19.99, 'GHS'));
        $this->assertSame(2000, Money::toMinor('2000.00', 'XAF'));
        // Large enough for the float error to exceed a fixed tolerance.
        foreach ([998877665544, 512345678901, 734567890123] as $minor) {
            $this->assertSame($minor, Money::toMinor(sprintf('%d.%02d', intdiv($minor, 100), $minor % 100), 'GHS'));
        }

        foreach ([['5000.5', 'XAF'], ['10.999', 'GHS'], ['1.0005', 'KWD']] as [$amount, $currency]) {
            try {
                Money::toMinor($amount, $currency);
                $this->fail("{$amount} {$currency} was rounded.");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_large_amounts_are_exact(): void
    {
        $this->assertSame(9007199254740993, Money::toMinor('90071992547409.93', 'GHS'));
        $this->assertSame('90071992547409.93', Money::toDecimal(9007199254740993, 'GHS'));
        $this->assertSame(PHP_INT_MAX, Money::toMinor('92233720368547758.07', 'GHS'));
        $this->assertFalse(Money::fits('92233720368547758.08', 'GHS'));
        $this->assertFalse(Money::fits('99999999999999999999999', 'XAF'));
    }

    public function test_a_single_comma_is_a_decimal_sign_and_never_dropped(): void
    {
        $this->assertSame(1250, Money::toMinor('12,50', 'GHS'));
        $this->assertSame(1250, Money::toMinor('12,5', 'GHS'));
        $this->assertSame(12, Money::toMinor('12,00', 'XAF'));

        // A thousand, or one and a quarter? Refused, whatever the currency.
        foreach (['GHS', 'XAF', 'KWD'] as $currency) {
            $this->assertFalse(Money::fits('1,250', $currency), $currency);
        }
        $this->assertFalse(Money::fits('12,50', 'XAF'));
        $this->assertFalse(Money::fits('1.000', 'XAF'), 'a thousand francs to a German speaker, not one');
        $this->assertFalse(Money::fits('1.250', 'GHS'));
        $this->assertSame(1250, Money::toMinor('1.250', 'KWD'));
    }

    public function test_anything_but_plain_digits_is_refused(): void
    {
        foreach (['', ' ', '.', ',', '1e3', '0x1F', '1,250.00', '1.250,00', '1 250', '1..5', '-1', '+5', 'NAN', "5\n5", '١٢'] as $amount) {
            $this->assertFalse(Money::fits($amount, 'GHS'), "[{$amount}] was accepted");
        }
        $this->assertFalse(Money::fits(NAN, 'GHS'));
        $this->assertFalse(Money::fits(INF, 'GHS'));
        $this->assertFalse(Money::fits(1e20, 'GHS'));
        $this->assertFalse(Money::fits(-1.5, 'GHS'));
    }

    public function test_floats_are_read_at_the_precision_they_hold(): void
    {
        $this->assertSame(30, Money::toMinor(0.1 + 0.2, 'GHS'));
        $this->assertSame(5997, Money::toMinor(3 * 19.99, 'GHS'));
        $this->assertSame(1500, Money::toMinor(15.0, 'GHS'));
        $this->assertFalse(Money::fits(15.555, 'GHS'));
    }

    public function test_plain_decimals_round_trip(): void
    {
        foreach ([[5, 'GHS', '0.05'], [0, 'GHS', '0.00'], [1500, 'XAF', '1500'], [1234, 'KWD', '1.234']] as [$minor, $currency, $text]) {
            $this->assertSame($text, Money::toDecimal($minor, $currency));
            $this->assertSame($minor, Money::toMinor($text, $currency));
        }
    }

    public function test_duration_ends_are_inclusive_and_never_overflow(): void
    {
        $start = CarbonImmutable::parse('2026-01-31');

        $this->assertSame('2026-02-27', DurationUnit::Month->endFrom($start, 1)->toDateString());
        $this->assertSame('2026-04-29', DurationUnit::Quarter->endFrom($start, 1)->toDateString());
        $this->assertSame('2027-01-30', DurationUnit::Year->endFrom($start, 1)->toDateString());
        $this->assertSame('2026-02-06', DurationUnit::Week->endFrom($start, 1)->toDateString());
        $this->assertSame('2026-01-31', DurationUnit::Day->endFrom($start, 1)->toDateString());
    }

    public function test_a_range_cannot_end_before_it_starts(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new RangeTerm(CarbonImmutable::parse('2026-05-01'), CarbonImmutable::parse('2026-04-01'));
    }
}
