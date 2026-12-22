<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Loan\BausparCalculator;
use PHPUnit\Framework\TestCase;

final class BausparCalculatorTest extends TestCase
{
    public function testAddsRatesSinceStichtagAndProjects(): void
    {
        $c = ['target_sum' => '70000.00', 'balance' => '20012.32', 'balance_date' => '2026-11-30', 'min_pct' => '40.00', 'annual_fee' => '21.00'];
        $r = BausparCalculator::evaluate($c, [
            ['datum' => '2026-11-26', 'betrag' => -379.29], // vor Stichtag, schon im Stand
            ['datum' => '2026-12-29', 'betrag' => -379.29],
        ], new \DateTimeImmutable('2027-01-05'));
        self::assertSame(379.29, $r['rate']);
        self::assertSame(round(20012.32 + 379.29 - 21, 2), $r['balance']);
        self::assertSame(28000.0, $r['min_amount']);
        self::assertNotNull($r['min_date']);
        self::assertSame('2028-10', $r['min_date']->format('Y-m'));
    }
}
