<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Loan\LoanCalculator;
use PHPUnit\Framework\TestCase;

final class LoanPlannedExtraTest extends TestCase
{
    public function testAnnualExtraInJulySkipsDoneYear(): void
    {
        $first = new \DateTimeImmutable('2027-01-01');
        $base = LoanCalculator::schedule(100000, 1.0, 500, $first);
        $with = LoanCalculator::schedule(100000, 1.0, 500, $first, 5000, 7, 2027);
        self::assertSame(0.0, $with['rows'][6]['extra']); // Juli 2027 übersprungen
        self::assertSame(5000.0, $with['rows'][18]['extra']); // Juli 2028
        self::assertLessThan(\count($base['rows']), \count($with['rows']));
        self::assertLessThan($base['interest_total'], $with['interest_total']);
    }
}
