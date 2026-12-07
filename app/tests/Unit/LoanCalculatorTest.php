<?php

namespace App\Tests\Unit;

use App\Loan\LoanCalculator;
use PHPUnit\Framework\TestCase;

final class LoanCalculatorTest extends TestCase
{
    public function testAnnuity(): void
    {
        // 100.000 € zu 3 %, Rate 600 €: erster Monat 250 € Zinsen, 350 € Tilgung
        $s = LoanCalculator::schedule(100000, 3.0, 600, new \DateTimeImmutable('2026-01-30'));
        self::assertSame(250.0, $s['rows'][0]['interest']);
        self::assertSame(350.0, $s['rows'][0]['principal']);
        self::assertSame(99650.0, $s['rows'][0]['balance']);
        self::assertFalse($s['endless']);
        self::assertSame('2044-01', $s['payoff']->format('Y-m')); // 216 Raten, ca. 18 Jahre
        self::assertEqualsWithDelta(0.0, end($s['rows'])['balance'], 0.001);
    }

    public function testRateTooLowNeverEnds(): void
    {
        $s = LoanCalculator::schedule(100000, 6.0, 400, new \DateTimeImmutable('2026-01-30'));
        self::assertTrue($s['endless']);
        self::assertNull($s['payoff']);
    }

    public function testPlannedBalanceMatchesSchedule(): void
    {
        $s = LoanCalculator::schedule(50000, 4.0, 500, new \DateTimeImmutable('2026-01-30'));
        self::assertSame($s['rows'][11]['balance'], LoanCalculator::plannedBalance(50000, 4.0, 500, 12));
        self::assertSame(12, LoanCalculator::monthsBetween(new \DateTimeImmutable('2025-01-15'), new \DateTimeImmutable('2026-01-15')));
        $years = LoanCalculator::byYear(LoanCalculator::schedule(10000, 3.0, 600, new \DateTimeImmutable('2026-11-30')));
        self::assertSame([2026, 2027, 2028], array_column($years, 'year'));
        self::assertSame(0.0, end($years)['balance']);
    }
}
