<?php

namespace Tests\Unit;

use App\Support\IndianFormat;
use Carbon\CarbonImmutable;
use Tests\TestCase;

class IndianFormatTest extends TestCase
{
    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    public function test_dates_are_rendered_in_ist_dd_mm_yyyy(): void
    {
        $this->assertSame('19/11/2026', IndianFormat::date('2026-11-18 20:00:00'));
        $this->assertSame('18/11/2026', IndianFormat::date('2026-11-18 10:00:00'));
        $this->assertSame('', IndianFormat::date(null));
    }

    public function test_times_use_ist_and_twelve_hour_notation(): void
    {
        $this->assertSame('18/11/2026, 03:30 PM', IndianFormat::dateTime('2026-11-18 10:00:00'));
        $this->assertSame('19/11/2026, 01:30 AM', IndianFormat::dateTime('2026-11-18 20:00:00'));
    }

    public function test_today_uses_the_ist_business_date(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-18 20:00:00', 'UTC'));

        $this->assertSame('2026-11-19', IndianFormat::todayIso());
    }

    public function test_amounts_use_indian_grouping_and_two_decimals(): void
    {
        $this->assertSame('1,00,000.00', IndianFormat::amount('100000'));
        $this->assertSame('1,23,45,678.50', IndianFormat::amount('12345678.50'));
        $this->assertSame('-800.00', IndianFormat::amount('-800.00'));
        $this->assertSame('0.00', IndianFormat::amount(0));
        $this->assertSame('₹1,00,000.00', IndianFormat::currency('100000'));
    }

    public function test_financial_year_follows_april_to_march(): void
    {
        $this->assertSame('2025-26', IndianFormat::financialYear('2026-03-31'));
        $this->assertSame('2026-27', IndianFormat::financialYear('2026-04-01'));
        $this->assertSame('2026-27', IndianFormat::financialYear('2026-11-18'));

        $this->assertSame(
            ['from' => '2026-04-01', 'to' => '2027-03-31'],
            IndianFormat::financialYearRange('2026-27')
        );
        $this->assertSame(
            ['from' => '2026-04-01', 'to' => '2026-06-30'],
            IndianFormat::quarterRange('2026-27', 1)
        );
        $this->assertSame(
            ['from' => '2027-01-01', 'to' => '2027-03-31'],
            IndianFormat::quarterRange('2026-27', 4)
        );
    }
}
