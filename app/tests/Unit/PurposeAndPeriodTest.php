<?php

namespace App\Tests\Unit;

use App\Hibiscus\HibiscusReader;
use App\Hibiscus\Period;
use PHPUnit\Framework\TestCase;

final class PurposeAndPeriodTest extends TestCase
{
    public function testJoinsHardWrappedPurposeWithoutSpace(): void
    {
        $row = ['zweck' => 'Rechnung 4711 Microsof', 'zweck2' => null, 'zweck3' => null];
        self::assertSame('Rechnung 4711 Microsof', HibiscusReader::joinPurpose($row));

        $row = ['zweck' => str_pad('ABC Microsof', 35, 'x', \STR_PAD_LEFT), 'zweck2' => 't Ireland', 'zweck3' => "Zeile drei\nvier"];
        self::assertSame(str_pad('ABC Microsof', 35, 'x', \STR_PAD_LEFT).'t Ireland Zeile drei vier', HibiscusReader::joinPurpose($row));

        self::assertSame('Miete Januar', HibiscusReader::joinPurpose(['zweck' => 'Miete', 'zweck2' => 'Januar']));
    }

    public function testPeriods(): void
    {
        $today = new \DateTimeImmutable('2026-12-07');
        self::assertNull(Period::range('alle', $today)[0]);
        self::assertSame(['2026-12-01', '2026-12-31'], array_map(fn ($d) => $d->format('Y-m-d'), Period::range('monat', $today)));
        self::assertSame(['2026-07-01', '2026-09-30'], array_map(fn ($d) => $d->format('Y-m-d'), Period::range('letztes-quartal', $today)));
        self::assertSame(['2025-01-01', '2026-12-31'], array_map(fn ($d) => $d->format('Y-m-d'), Period::range('letztes-und-jahr', $today)));
        self::assertFalse(Period::isValid('quatsch'));
    }
}
