<?php

namespace App\Support;

use App\Services\Finance\Money;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use InvalidArgumentException;

/**
 * Single source of truth for India-facing presentation.
 *
 * Storage and APIs stay unchanged: dates are persisted/transported as
 * YYYY-MM-DD and timestamps remain UTC. Only user-facing strings (invoices,
 * CSV exports, report labels) are converted, always in Asia/Kolkata.
 */
final class IndianFormat
{
    public const TIMEZONE = 'Asia/Kolkata';

    public const CURRENCY_SYMBOL = '₹';

    /** Business date used when a caller does not supply one. */
    public static function todayIso(): string
    {
        return CarbonImmutable::now(self::TIMEZONE)->toDateString();
    }

    public static function date(DateTimeInterface|string|null $value): string
    {
        if ($value === null || $value === '') {
            return '';
        }

        return self::carbon($value)->format('d/m/Y');
    }

    public static function dateTime(DateTimeInterface|string|null $value): string
    {
        if ($value === null || $value === '') {
            return '';
        }

        return self::carbon($value)->format('d/m/Y, h:i A');
    }

    /** Plain decimal with Indian digit grouping, e.g. 100000 -> 1,00,000.00. */
    public static function amount(string|int|float|null $value): string
    {
        $minor = Money::toMinor($value ?? 0);
        $sign = $minor < 0 ? '-' : '';
        $absolute = abs($minor);
        $digits = (string) intdiv($absolute, 100);
        $paise = $absolute % 100;

        return $sign.self::group($digits).'.'.str_pad((string) $paise, 2, '0', STR_PAD_LEFT);
    }

    /** Rupee symbol plus Indian grouping, e.g. ₹1,00,000.00. */
    public static function currency(string|int|float|null $value): string
    {
        return self::CURRENCY_SYMBOL.self::amount($value);
    }

    /** FY containing the given date, labelled like "2026-27". */
    public static function financialYear(DateTimeInterface|string|null $value = null): string
    {
        $date = $value === null ? CarbonImmutable::now(self::TIMEZONE) : self::carbon($value);
        $year = (int) $date->format('Y');

        return (int) $date->format('m') >= 4
            ? $year.'-'.str_pad((string) (($year + 1) % 100), 2, '0', STR_PAD_LEFT)
            : ($year - 1).'-'.str_pad((string) ($year % 100), 2, '0', STR_PAD_LEFT);
    }

    /**
     * Resolve an FY label ("2026-27", "2026") to its April–March bounds.
     *
     * @return array{from: string, to: string}
     */
    public static function financialYearRange(string $financialYear): array
    {
        if (! preg_match('/^(\d{4})(?:-?\d{2})?$/', trim($financialYear), $matches)) {
            throw new InvalidArgumentException('Invalid financial year.');
        }

        $start = (int) $matches[1];

        return [
            'from' => $start.'-04-01',
            'to' => ($start + 1).'-03-31',
        ];
    }

    /**
     * Indian quarter boundaries inside an FY: Q1 Apr–Jun … Q4 Jan–Mar.
     *
     * @return array{from: string, to: string}
     */
    public static function quarterRange(string $financialYear, int $quarter): array
    {
        if ($quarter < 1 || $quarter > 4) {
            throw new InvalidArgumentException('Invalid quarter.');
        }

        $bounds = self::financialYearRange($financialYear);
        $start = CarbonImmutable::parse($bounds['from'])->addMonths(($quarter - 1) * 3);

        return [
            'from' => $start->toDateString(),
            'to' => $start->addMonths(3)->subDay()->toDateString(),
        ];
    }

    private static function carbon(DateTimeInterface|string $value): CarbonImmutable
    {
        return CarbonImmutable::parse($value)->setTimezone(self::TIMEZONE);
    }

    private static function group(string $digits): string
    {
        $lastThree = substr($digits, -3);
        $rest = substr($digits, 0, -3);

        if ($rest === '') {
            return $lastThree;
        }

        return (string) preg_replace('/\B(?=(\d{2})+(?!\d))/', ',', $rest).','.$lastThree;
    }
}
