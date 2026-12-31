<?php

namespace App\Services;

use InvalidArgumentException;

/**
 * Decimal money arithmetic on strings via BCMath. No float ever touches a
 * price (spec §3). Requires the bcmath extension — verify on the target
 * machine before running (see README).
 * Rounding: HALF_UP to 2 places at line level; totals are sums of rounded
 * lines so an invoice always adds up.
 */
final class Money
{
    public static function normalize(string|int $value): string
    {
        $value = trim((string) $value);
        if (! preg_match('/^-?\d+(\.\d+)?$/', $value)) {
            throw new InvalidArgumentException("Invalid money value: {$value}");
        }

        return self::roundHalfUp($value, 2);
    }

    public static function add(string ...$values): string
    {
        $sum = '0';
        foreach ($values as $value) {
            $sum = bcadd($sum, $value, 4);
        }

        return self::roundHalfUp($sum, 2);
    }

    public static function sub(string $a, string $b): string
    {
        return self::roundHalfUp(bcsub($a, $b, 4), 2);
    }

    public static function mul(string $a, string|int $b): string
    {
        return self::roundHalfUp(bcmul($a, (string) $b, 4), 2);
    }

    /** Percentage of an amount, e.g. percentOf('200.00', '10') = '20.00'. */
    public static function percentOf(string $amount, string $percent): string
    {
        return self::roundHalfUp(bcdiv(bcmul($amount, $percent, 6), '100', 6), 2);
    }

    /** $amount * $weight / $total, HALF_UP to 2 places (proportional splits). */
    public static function roundRatio(string $amount, string $weight, string $total): string
    {
        if (self::compare($total, '0') === 0) {
            return '0.00';
        }

        return self::roundHalfUp(bcdiv(bcmul($amount, $weight, 6), $total, 6), 2);
    }

    public static function half(string $amount): string
    {
        return self::roundHalfUp(bcdiv($amount, '2', 4), 2);
    }

    public static function compare(string $a, string $b): int
    {
        return bccomp($a, $b, 2);
    }

    public static function min(string $a, string $b): string
    {
        return self::compare($a, $b) <= 0 ? self::normalize($a) : self::normalize($b);
    }

    public static function max(string $a, string $b): string
    {
        return self::compare($a, $b) >= 0 ? self::normalize($a) : self::normalize($b);
    }

    public static function isNegative(string $a): bool
    {
        return self::compare($a, '0') < 0;
    }

    /** Clamp a discount so it can never exceed its base or go below zero. */
    public static function clampDiscount(string $discount, string $base): string
    {
        return self::min(self::max($discount, '0.00'), self::max($base, '0.00'));
    }

    private static function roundHalfUp(string $value, int $scale): string
    {
        $negative = str_starts_with($value, '-');
        $abs = $negative ? substr($value, 1) : $value;
        $factor = bcpow('10', (string) $scale, 0);
        $shifted = bcadd(bcmul($abs, $factor, $scale + 2), '0.5', $scale + 2);
        $whole = bcdiv($shifted, '1', 0);
        $result = bcdiv($whole, $factor, $scale);

        return ($negative && bccomp($result, '0', $scale) !== 0) ? '-'.$result : $result;
    }
}
