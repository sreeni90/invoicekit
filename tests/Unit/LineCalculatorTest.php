<?php

namespace Tests\Unit;

use App\Support\Billing\LineCalculator;
use App\Support\Billing\Money;
use App\Support\Billing\Percent;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class LineCalculatorTest extends TestCase
{
    /** A08-T01: 2 × $125, 10% off, 8% tax on the discounted amount. */
    public function test_the_handbook_example_gives_discount_25_tax_18_and_total_243(): void
    {
        $line = LineCalculator::line(2, 12500, 1000, 800);

        $this->assertSame(['base_minor' => 25000, 'discount_minor' => 2500, 'tax_minor' => 1800, 'total_minor' => 24300], $line);
    }

    /** A08-T02: 10% of five cents is half a cent, rounded up to one. */
    public function test_ten_percent_tax_on_five_cents_rounds_half_up_to_one_cent(): void
    {
        $this->assertSame(1, LineCalculator::line(1, 5, 0, 1000)['tax_minor']);
        $this->assertSame(6, LineCalculator::line(1, 5, 0, 1000)['total_minor']);
    }

    public static function roundingCases(): array
    {
        // quantity, unit, discount bps, tax bps, expected discount, tax, total
        return [
            'below half rounds down' => [1, 4, 0, 1000, 0, 0, 4],           // 0.4 cent
            'exactly half rounds up' => [1, 15, 0, 1000, 0, 2, 17],         // 1.5 cents
            'discount rounds half up first' => [1, 5, 1000, 0, 1, 0, 4],    // 0.5 cent off
            'tax on the rounded net' => [3, 333, 1500, 825, 150, 70, 919],  // 999 − 149.85→150 = 849; 849 × 8.25% = 70.04→70
            'hundred percent discount' => [2, 12500, 10000, 800, 25000, 0, 0],
            'hundred percent tax' => [1, 1001, 0, 10000, 0, 1001, 2002],
            'zero price' => [5, 0, 1000, 800, 0, 0, 0],
            'fractional rates' => [7, 1999, 1250, 1975, 1749, 2418, 14662], // 13993 − 1749.125→1749 = 12244; × 19.75% = 2418.19→2418
        ];
    }

    #[DataProvider('roundingCases')]
    public function test_line_rounding(int $qty, int $unit, int $disc, int $tax, int $eDiscount, int $eTax, int $eTotal): void
    {
        $line = LineCalculator::line($qty, $unit, $disc, $tax);

        $this->assertSame($eDiscount, $line['discount_minor']);
        $this->assertSame($eTax, $line['tax_minor']);
        $this->assertSame($eTotal, $line['total_minor']);
        $this->assertSame($line['base_minor'] - $line['discount_minor'] + $line['tax_minor'], $line['total_minor']);
    }

    public function test_document_totals_add_the_rounded_lines(): void
    {
        // Two lines whose unrounded tax would sum to a different cent.
        $a = LineCalculator::line(1, 5, 0, 1000); // tax 0.5 → 1
        $b = LineCalculator::line(1, 5, 0, 1000);
        $totals = LineCalculator::totals([$a, $b]);

        $this->assertSame(['subtotal_minor' => 10, 'discount_minor' => 0, 'tax_minor' => 2, 'total_minor' => 12], $totals);
    }

    public function test_bounds_are_checked(): void
    {
        foreach ([[0, 100, 0, 0], [100_001, 1, 0, 0], [1, -1, 0, 0], [1, Money::MAX_UNIT_MINOR + 1, 0, 0], [1, 1, 10001, 0], [1, 1, 0, -1]] as $args) {
            try {
                LineCalculator::line(...$args);
                $this->fail('Accepted '.json_encode($args));
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        // The largest allowed line stays exact.
        $max = LineCalculator::line(LineCalculator::MAX_QUANTITY, Money::MAX_UNIT_MINOR, 3333, 9999);
        $this->assertSame(99_999_999_900_000, $max['base_minor']);
        $this->assertIsInt($max['total_minor']);
    }

    public function test_money_is_parsed_and_printed_without_floats(): void
    {
        $this->assertSame(12500, Money::parse('125'));
        $this->assertSame(12500, Money::parse('125.00'));
        $this->assertSame(12550, Money::parse('125.5'));
        $this->assertSame(1, Money::parse('0.01'));
        $this->assertSame(123456789, Money::parse('1,234,567.89'));
        // 0.1 + 0.2 style inputs stay exact.
        $this->assertSame(30, Money::parse('0.10') + Money::parse('0.20'));
        $this->assertSame('$243.00', Money::format(24300, 'USD'));
        $this->assertSame('₹1,234,567.89', Money::format(123456789, 'INR'));
        $this->assertSame('CHF 0.05', Money::format(5, 'CHF'));
        foreach (['', '1.234', '-5', '1e3', 'abc', '12.', '.5'] as $bad) {
            try {
                Money::parse($bad);
                $this->fail('Accepted '.$bad);
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_percent_is_parsed_to_basis_points(): void
    {
        $this->assertSame(1000, Percent::parse('10'));
        $this->assertSame(825, Percent::parse('8.25'));
        $this->assertSame(10000, Percent::parse('100'));
        $this->assertSame(0, Percent::parse(''));
        $this->assertSame('8.25', Percent::format(825));
        $this->assertSame('8.5', Percent::format(850));
        $this->assertSame('10', Percent::format(1000));
        $this->expectException(InvalidArgumentException::class);
        Percent::parse('100.01');
    }
}
