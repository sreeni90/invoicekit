<?php

namespace App\Support\Billing;

use InvalidArgumentException;

/**
 * Amounts are whole numbers of minor units (cents). Text is parsed and
 * printed with string and integer arithmetic only, never with floats.
 */
final class Money
{
    /** Two-decimal currencies a workspace can bill in. */
    public const CURRENCIES = [
        'USD' => '$', 'EUR' => '€', 'GBP' => '£', 'INR' => '₹', 'AUD' => 'A$', 'CAD' => 'C$',
        'NZD' => 'NZ$', 'SGD' => 'S$', 'CHF' => 'CHF ', 'ZAR' => 'R', 'AED' => 'AED ', 'SEK' => 'SEK ',
        'NOK' => 'NOK ', 'DKK' => 'DKK ', 'MXN' => 'MX$', 'BRL' => 'R$', 'PHP' => '₱', 'MYR' => 'RM',
    ];

    /** Largest unit price: 9,999,999.99. */
    public const MAX_UNIT_MINOR = 999_999_999;

    /** Largest document or payment amount: 999,999,999,999.99. */
    public const MAX_AMOUNT_MINOR = 99_999_999_999_999;

    /** The pattern an amount field accepts: digits with an optional dot and up to two decimals. */
    public const PATTERN = '/^\d{1,12}(\.\d{1,2})?$/';

    public static function parse(string $value): int
    {
        $value = trim(str_replace([',', ' '], '', $value));
        if (! preg_match(self::PATTERN, $value)) {
            throw new InvalidArgumentException('Not an amount.');
        }

        [$whole, $fraction] = array_pad(explode('.', $value, 2), 2, '');
        $minor = (int) $whole * 100 + (int) str_pad($fraction, 2, '0');

        if ($minor > self::MAX_AMOUNT_MINOR) {
            throw new InvalidArgumentException('Amount too large.');
        }

        return $minor;
    }

    /** 24300 → "243.00"; with grouping 123456789 → "1,234,567.89". */
    public static function decimal(int $minor, bool $group = false): string
    {
        $sign = $minor < 0 ? '-' : '';
        $minor = abs($minor);
        $whole = intdiv($minor, 100);
        $cents = str_pad((string) ($minor % 100), 2, '0', STR_PAD_LEFT);

        return $sign.($group ? number_format($whole, 0, '.', ',') : (string) $whole).'.'.$cents;
    }

    /** "$243.00", or "CHF 243.00" for currencies without a one-glyph symbol. */
    public static function format(int $minor, string $currency): string
    {
        $symbol = self::CURRENCIES[$currency] ?? $currency.' ';
        $sign = $minor < 0 ? '-' : '';

        return $sign.$symbol.self::decimal(abs($minor), true);
    }

    public static function isCurrency(string $code): bool
    {
        return array_key_exists($code, self::CURRENCIES);
    }
}
