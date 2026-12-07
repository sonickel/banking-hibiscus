<?php

declare(strict_types=1);

namespace App\Hibiscus;

/**
 * Vordefinierte Zeiträume für die Umsatzliste (wie in WISO Mein Geld) plus freier Zeitraum.
 */
final class Period
{
    public const ALL = 'alle';
    public const CUSTOM = 'frei';

    /** Schlüssel => Bezeichnung, in der Reihenfolge der Auswahlliste. Leere Bezeichnung = Trennlinie. */
    public const CHOICES = [
        self::ALL => 'Gesamter Zeitraum',
        'monat' => 'Aktueller Monat',
        'quartal' => 'Aktuelles Quartal',
        'halbjahr' => 'Aktuelles Halbjahr',
        'jahr' => 'Aktuelles Jahr',
        'letzter-monat' => 'Letzter Monat',
        'letzter-und-monat' => 'Letzter und aktueller Monat',
        'letztes-quartal' => 'Letztes Quartal',
        'letztes-halbjahr' => 'Letztes Halbjahr',
        'letztes-jahr' => 'Letztes Jahr',
        'letztes-und-jahr' => 'Letztes und aktuelles Jahr',
        '6-monate' => 'Letzte 6 Monate',
        '12-monate' => 'Letzte 12 Monate',
        'naechster-monat' => 'Nächster Monat',
        'naechstes-quartal' => 'Nächstes Quartal',
        'naechstes-jahr' => 'Nächstes Jahr',
        self::CUSTOM => 'Freier Zeitraum',
    ];

    public static function isValid(?string $key): bool
    {
        return null !== $key && \array_key_exists($key, self::CHOICES);
    }

    /**
     * @return array{0: ?\DateTimeImmutable, 1: ?\DateTimeImmutable} Von/Bis (inklusive), null = offen
     */
    public static function range(string $key, \DateTimeImmutable $today): array
    {
        $t = $today->setTime(0, 0);
        $y = (int) $t->format('Y');
        $m = (int) $t->format('n');
        $q = intdiv($m - 1, 3);          // 0..3
        $h = intdiv($m - 1, 6);          // 0..1

        $month = static fn (int $year, int $mon): \DateTimeImmutable => $t->setDate($year, 1, 1)->modify(sprintf('+%d months', $mon - 1));
        $end = static fn (\DateTimeImmutable $start, int $months): \DateTimeImmutable => $start->modify(sprintf('+%d months -1 day', $months));

        $thisMonth = $month($y, $m);
        $thisQuarter = $month($y, $q * 3 + 1);
        $thisHalf = $month($y, $h * 6 + 1);
        $thisYear = $month($y, 1);

        return match ($key) {
            'monat' => [$thisMonth, $end($thisMonth, 1)],
            'quartal' => [$thisQuarter, $end($thisQuarter, 3)],
            'halbjahr' => [$thisHalf, $end($thisHalf, 6)],
            'jahr' => [$thisYear, $end($thisYear, 12)],
            'letzter-monat' => [$thisMonth->modify('-1 month'), $thisMonth->modify('-1 day')],
            'letzter-und-monat' => [$thisMonth->modify('-1 month'), $end($thisMonth, 1)],
            'letztes-quartal' => [$thisQuarter->modify('-3 months'), $thisQuarter->modify('-1 day')],
            'letztes-halbjahr' => [$thisHalf->modify('-6 months'), $thisHalf->modify('-1 day')],
            'letztes-jahr' => [$thisYear->modify('-1 year'), $thisYear->modify('-1 day')],
            'letztes-und-jahr' => [$thisYear->modify('-1 year'), $end($thisYear, 12)],
            '6-monate' => [$t->modify('-6 months +1 day'), $t],
            '12-monate' => [$t->modify('-12 months +1 day'), $t],
            'naechster-monat' => [$thisMonth->modify('+1 month'), $end($thisMonth->modify('+1 month'), 1)],
            'naechstes-quartal' => [$thisQuarter->modify('+3 months'), $end($thisQuarter->modify('+3 months'), 3)],
            'naechstes-jahr' => [$thisYear->modify('+1 year'), $end($thisYear->modify('+1 year'), 12)],
            default => [null, null],
        };
    }
}
