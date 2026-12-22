<?php

namespace App\Support\Billing;

use InvalidArgumentException;

/**
 * The one place amounts are calculated. Integer minor units only.
 *
 *   base     = quantity × unit
 *   discount = round_half_up(base × discount_bps / 10000)
 *   net      = base − discount
 *   tax      = round_half_up(net × tax_bps / 10000)
 *   total    = net + tax
 *
 * A document's totals are the sums of its rounded lines. Totals sent by a
 * browser are never used.
 */
final class LineCalculator
{
    public const MAX_QUANTITY = 100_000;

    /** Keeps base × 10000 far below PHP_INT_MAX (9.2 × 10^18). */
    public const MAX_BASE_MINOR = 100_000_000_000_000;

    public const MAX_LINES = 100;

    /**
     * @return array{base_minor: int, discount_minor: int, tax_minor: int, total_minor: int}
     */
    public static function line(int $quantity, int $unitMinor, int $discountBps = 0, int $taxBps = 0): array
    {
        if ($quantity < 1 || $quantity > self::MAX_QUANTITY) {
            throw new InvalidArgumentException('Quantity must be a whole number from 1 to '.self::MAX_QUANTITY.'.');
        }
        if ($unitMinor < 0 || $unitMinor > Money::MAX_UNIT_MINOR) {
            throw new InvalidArgumentException('Unit price out of range.');
        }
        foreach ([$discountBps, $taxBps] as $bps) {
            if ($bps < 0 || $bps > Percent::MAX_BPS) {
                throw new InvalidArgumentException('Rates run from 0 to 100%.');
            }
        }

        $base = $quantity * $unitMinor;
        if ($base > self::MAX_BASE_MINOR) {
            throw new InvalidArgumentException('Line amount too large.');
        }

        $discount = self::share($base, $discountBps);
        $net = $base - $discount;
        $tax = self::share($net, $taxBps);

        return [
            'base_minor' => $base,
            'discount_minor' => $discount,
            'tax_minor' => $tax,
            'total_minor' => $net + $tax,
        ];
    }

    /**
     * Sum already-calculated lines.
     *
     * @param  iterable<array{base_minor: int, discount_minor: int, tax_minor: int, total_minor: int}>  $lines
     * @return array{subtotal_minor: int, discount_minor: int, tax_minor: int, total_minor: int}
     */
    public static function totals(iterable $lines): array
    {
        $totals = ['subtotal_minor' => 0, 'discount_minor' => 0, 'tax_minor' => 0, 'total_minor' => 0];
        foreach ($lines as $line) {
            $totals['subtotal_minor'] += (int) $line['base_minor'];
            $totals['discount_minor'] += (int) $line['discount_minor'];
            $totals['tax_minor'] += (int) $line['tax_minor'];
            $totals['total_minor'] += (int) $line['total_minor'];
        }
        if ($totals['total_minor'] > Money::MAX_AMOUNT_MINOR) {
            throw new InvalidArgumentException('Document total too large.');
        }

        return $totals;
    }

    /** amount × bps / 10000, rounded half up to a whole minor unit. Both inputs are non-negative. */
    public static function share(int $amountMinor, int $bps): int
    {
        return intdiv($amountMinor * $bps + 5000, 10000);
    }
}
