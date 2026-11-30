<?php

namespace App\Services\Finance;

/**
 * Minor-unit money helpers.
 *
 * All arithmetic is performed on integer paise/cents to avoid binary floating
 * point rounding. Formatting preserves the database's decimal:2 shape.
 */
final class Money
{
    public static function toMinor(int|float|string|null $amount): int
    {
        if ($amount === null || $amount === '') {
            return 0;
        }

        $normalized = trim((string) $amount);

        if ($normalized === '') {
            return 0;
        }

        $negative = str_starts_with($normalized, '-');
        $normalized = ltrim($normalized, '+-');

        if (! str_contains($normalized, '.')) {
            $minor = ((int) $normalized) * 100;
        } else {
            [$whole, $fraction] = array_pad(explode('.', $normalized, 2), 2, '0');
            $fraction = substr(str_pad(preg_replace('/\D/', '', $fraction) ?? '0', 2, '0'), 0, 2);
            $minor = (((int) preg_replace('/\D/', '', $whole)) * 100) + (int) $fraction;
        }

        return $negative ? -$minor : $minor;
    }

    public static function fromMinor(int $minor): string
    {
        $negative = $minor < 0;
        $minor = abs($minor);
        $whole = intdiv($minor, 100);
        $fraction = $minor % 100;

        return ($negative ? '-' : '').$whole.'.'.str_pad((string) $fraction, 2, '0', STR_PAD_LEFT);
    }

    public static function format(int|float|string|null $amount): string
    {
        return self::fromMinor(self::toMinor($amount));
    }

    public static function add(string|int $a, string|int $b): string
    {
        $left = is_int($a) ? $a : self::toMinor($a);
        $right = is_int($b) ? $b : self::toMinor($b);

        return self::fromMinor($left + $right);
    }

    public static function subtract(string|int $a, string|int $b): string
    {
        $left = is_int($a) ? $a : self::toMinor($a);
        $right = is_int($b) ? $b : self::toMinor($b);

        return self::fromMinor($left - $right);
    }
}
