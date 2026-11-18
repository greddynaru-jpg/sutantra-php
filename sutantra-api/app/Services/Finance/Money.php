<?php

namespace App\Services\Finance;

use InvalidArgumentException;

/**
 * Integer-minor-unit money helper.
 *
 * All finance amounts are stored with two decimal places. Converting to paise
 * and using integer arithmetic avoids floating-point drift when totals are
 * summed or reversed.
 */
final class Money
{
    public static function toMinor(string|int|float $amount): int
    {
        $value = trim((string) $amount);

        if (! preg_match('/^-?\d+(\.\d{1,2})?$/', $value)) {
            throw new InvalidArgumentException('Invalid money amount.');
        }

        $negative = str_starts_with($value, '-');
        $absolute = ltrim($value, '-');
        $parts = array_pad(explode('.', $absolute, 2), 2, '');
        $minor = ((int) $parts[0] * 100) + (int) str_pad($parts[1], 2, '0');

        return $negative ? -$minor : $minor;
    }

    public static function fromMinor(int $minor): string
    {
        $sign = $minor < 0 ? '-' : '';
        $absolute = abs($minor);

        return sprintf('%s%d.%02d', $sign, intdiv($absolute, 100), $absolute % 100);
    }

    public static function format(string|int|float $amount): string
    {
        return self::fromMinor(self::toMinor($amount));
    }
}
