<?php

namespace App\Tests\Unit;

use App\Forecast\ForecastBuilder;
use App\Forecast\RecurringDetector;
use PHPUnit\Framework\TestCase;

final class RecurringDetectorTest extends TestCase
{
    private static function tx(int $id, string $date, float $amount, string $name, string $iban = '', string $purpose = ''): array
    {
        return ['id' => $id, 'datum' => $date, 'betrag' => $amount, 'empfaenger_name' => $name, 'empfaenger_konto' => $iban, 'zweck_full' => $purpose];
    }

    public function testDetectsMonthlyQuarterlyYearlyAndIgnoresIrregular(): void
    {
        $tx = [];
        $id = 1;
        foreach (['2026-06-01', '2026-07-01', '2026-08-03', '2026-09-01', '2026-10-01', '2026-11-02'] as $d) {
            $tx[] = self::tx($id++, $d, -950, 'Hausverwaltung', 'DE22 5001 0517 0000 2222 22', 'Miete');
            $tx[] = self::tx($id++, $d, -14.99, 'PayPal Europe', 'LU89751000135104200E', '1234/PP.1/. Netflix.com, Ihr Einkauf bei Netflix');
        }
        foreach (['2026-01-15', '2026-04-15', '2026-07-15', '2026-10-15'] as $d) {
            $tx[] = self::tx($id++, $d, -55.08, 'Rundfunk ARD', 'DE66', 'Beitrag');
        }
        $tx[] = self::tx($id++, '2025-01-02', -486.2, 'HUK-COBURG', 'DE77', 'Kfz 2025');
        $tx[] = self::tx($id++, '2026-01-02', -512.4, 'HUK-COBURG', 'DE77', 'Kfz 2026');
        foreach (['2026-08-03', '2026-08-20', '2026-09-28', '2026-11-30'] as $d) {
            $tx[] = self::tx($id++, $d, -30, 'Amazon', 'DE01', 'Bestellung '.$d);
        }
        // andere PayPal-Zahlungen dürfen Netflix nicht verwässern
        $tx[] = self::tx($id++, '2026-09-12', -80, 'PayPal Europe', 'LU89751000135104200E', '999/PP.1/. Zalando, Ihr Einkauf bei Zalando');

        $found = [];
        foreach (RecurringDetector::detect($tx, new \DateTimeImmutable('2026-12-07')) as $s) {
            $found[$s['name'].'|'.$s['interval']] = $s;
        }

        self::assertArrayHasKey('Hausverwaltung|monthly', $found);
        self::assertSame('2027-01-02', $found['Hausverwaltung|monthly']['next']->format('Y-m-d')); // letzte Buchung 02.11. + 2 Monate (Dezember steht schon aus)
        self::assertArrayHasKey('PayPal Europe|monthly', $found);
        self::assertSame(-14.99, $found['PayPal Europe|monthly']['amount']);
        self::assertArrayHasKey('Rundfunk ARD|quarterly', $found);
        self::assertSame('2027-01-15', $found['Rundfunk ARD|quarterly']['next']->format('Y-m-d'));
        self::assertArrayHasKey('HUK-COBURG|yearly', $found);
        self::assertArrayNotHasKey('Amazon|monthly', $found);
    }

    public function testStoppedSeriesIsDropped(): void
    {
        $tx = [];
        foreach (['2026-01-10', '2026-02-10', '2026-03-10', '2026-04-10'] as $i => $d) {
            $tx[] = self::tx($i, $d, -9.99, 'Altes Abo', 'DE99');
        }
        self::assertSame([], RecurringDetector::detect($tx, new \DateTimeImmutable('2026-12-07')));
    }

    public function testOccurrences(): void
    {
        $d = ForecastBuilder::occurrences(new \DateTimeImmutable('2027-01-31'), 'monthly', new \DateTimeImmutable('2027-02-01'), new \DateTimeImmutable('2027-02-28'), new \DateTimeImmutable('2026-12-07'), null);
        self::assertSame(['2027-02-28'], array_map(fn ($x) => $x->format('Y-m-d'), $d));
        $d = ForecastBuilder::occurrences(new \DateTimeImmutable('2027-01-31'), 'monthly', new \DateTimeImmutable('2027-03-01'), new \DateTimeImmutable('2027-03-31'), new \DateTimeImmutable('2026-12-07'), new \DateTimeImmutable('2027-02-28'));
        self::assertSame([], $d);
    }
}
