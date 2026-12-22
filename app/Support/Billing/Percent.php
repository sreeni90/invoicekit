<?php

namespace App\Support\Billing;

use InvalidArgumentException;

/**
 * Rates are whole basis points: 10000 is 100%, 825 is 8.25%. Parsed from
 * text without floats so "8.25" is exactly 825.
 */
final class Percent
{
    public const MAX_BPS = 10000;

    public const PATTERN = '/^\d{1,3}(\.\d{1,2})?$/';

    public static function parse(?string $value): int
    {
        $value = trim((string) $value);
        if ($value === '') {
            return 0;
        }
        $value = rtrim($value, '%');
        if (! preg_match(self::PATTERN, $value)) {
            throw new InvalidArgumentException('Not a rate.');
        }

        [$whole, $fraction] = array_pad(explode('.', $value, 2), 2, '');
        $bps = (int) $whole * 100 + (int) str_pad($fraction, 2, '0');
        if ($bps > self::MAX_BPS) {
            throw new InvalidArgumentException('Rate above 100%.');
        }

        return $bps;
    }

    /** 825 → "8.25", 1000 → "10", 0 → "0". */
    public static function format(int $bps): string
    {
        $whole = intdiv($bps, 100);
        $fraction = $bps % 100;

        return $fraction === 0 ? (string) $whole : $whole.'.'.rtrim(str_pad((string) $fraction, 2, '0', STR_PAD_LEFT), '0');
    }
}
