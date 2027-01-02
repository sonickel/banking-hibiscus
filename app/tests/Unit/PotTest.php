<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Category\TxParts;
use App\Pot\PotLedger;
use App\Pot\PotRuleRunner;
use App\Pot\PotStatement;
use PHPUnit\Framework\TestCase;

final class PotTest extends TestCase
{
    public function testRestAndEmptyFieldsFollowTheBooking(): void
    {
        $parts = TxParts::resolve(-80.0, 5, null, [
            ['category_id' => null, 'pot_id' => 1, 'amount' => '-35.00'],
            ['category_id' => 7, 'pot_id' => null, 'amount' => '-10.00'],
        ]);

        self::assertSame([
            ['category' => 5, 'pot' => 1, 'amount' => -35.0],
            ['category' => 7, 'pot' => null, 'amount' => -10.0],
            ['category' => 5, 'pot' => null, 'amount' => -35.0],
        ], $parts);
    }

    public function testWithoutSplitsTheWholeBookingIsOnePart(): void
    {
        self::assertSame([['category' => null, 'pot' => 2, 'amount' => 150.0]], TxParts::resolve(150.0, null, 2, []));
    }

    public function testSummarySeparatesForeignReservedAndOwedMoney(): void
    {
        $pot = static fn (bool $foreign, float $balance) => ['is_foreign' => $foreign, 'archived' => false, 'balance' => $balance];
        $s = PotLedger::summary(5000.0, [1 => $pot(true, 365.0), 2 => $pot(true, -40.0), 3 => $pot(false, 600.0), 4 => $pot(false, -5.0)]);

        self::assertSame(4635.0, $s['own']);
        self::assertSame(365.0, $s['foreign']);
        self::assertSame(40.0, $s['owed'], 'Ausgelegtes Geld erhöht das eigene nicht');
        self::assertSame(4035.0, $s['free']);
    }

    public function testSummaryWithoutPotsIsTheAccountTotal(): void
    {
        $s = PotLedger::summary(1234.56, []);
        self::assertSame(1234.56, $s['own']);
        self::assertFalse($s['has_foreign']);
    }

    public function testStatementCarriesEarlierRowsIntoTheOpeningBalance(): void
    {
        $rows = [['date' => '2026-11-30', 'amount' => 300.0], ['date' => '2026-12-01', 'amount' => 150.1], ['date' => '2026-12-31', 'amount' => -35.2], ['date' => '2027-01-01', 'amount' => 9.0]];
        $s = PotStatement::period($rows, new \DateTimeImmutable('2026-12-01'), new \DateTimeImmutable('2026-12-31'));

        self::assertSame([300.0, 150.1, -35.2, 414.9], [$s['opening'], $s['income'], $s['expense'], $s['closing']]);
        self::assertCount(2, $s['rows']);
        self::assertSame(423.9, PotStatement::period($rows, null, null)['closing']);
    }

    public function testRuleAppliesOnlyFromItsStartDate(): void
    {
        $rule = ['id' => 9, 'pot_id' => 3, 'field' => 'name', 'pattern' => 'Oma', 'direction' => 1, 'amount' => null, 'purpose_contains' => null, 'valid_from' => '2026-12-01'];
        $tx = ['empfaenger_name' => 'Oma Erna', 'empfaenger_konto' => '', 'zweck_full' => '', 'art' => '', 'betrag' => 50.0];

        self::assertNull(PotRuleRunner::match([$rule], $tx + ['datum' => '2026-11-30']));
        self::assertSame([3, 9], PotRuleRunner::match([$rule], $tx + ['datum' => '2026-12-01']));
        self::assertNull(PotRuleRunner::match([$rule], ['betrag' => -50.0] + $tx + ['datum' => '2026-12-05']));
    }
}
