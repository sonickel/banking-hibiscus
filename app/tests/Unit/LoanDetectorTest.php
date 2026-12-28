<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Loan\LoanDetector;
use PHPUnit\Framework\TestCase;

final class LoanDetectorTest extends TestCase
{
    public function testStagedPayoutsCommitmentAndRate(): void
    {
        $b = static fn (string $d, float $v, string $z = '') => ['datum' => $d, 'betrag' => $v, 'zweck' => $z];
        $r = LoanDetector::detect([
            $b('2021-03-31', -85.00, 'Bereitstellungszinsen'),
            $b('2021-05-10', -40000.00),
            $b('2021-06-30', -60.00, 'Zinsen'),
            $b('2021-08-02', -80000.00),
            $b('2021-09-30', 420.04), $b('2021-10-30', 420.04), $b('2021-11-30', 420.04),
            $b('2021-12-15', 5000.00),
        ]);
        self::assertSame(120000.0, $r['principal']);
        self::assertSame('2021-05-10', $r['start_date']);
        self::assertCount(2, $r['payouts']);
        self::assertSame(145.0, $r['commitment_interest']);
        self::assertSame(420.04, $r['monthly_rate']);
        self::assertSame('2021-09-30', $r['rate_since']);
    }
}
