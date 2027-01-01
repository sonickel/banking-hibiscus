<?php

declare(strict_types=1);

namespace App\Analysis;

/**
 * Zeitachse des Verlaufs: der gewählte Zeitraum, je nach Länge in Tage, Wochen, Monate oder Quartale geteilt.
 * Jeder Tag ist gleich breit, damit Kontostand und Zu-/Abgänge genau untereinander passen.
 */
final class Timeline
{
    private const MONTHS = ['Jan', 'Feb', 'Mär', 'Apr', 'Mai', 'Jun', 'Jul', 'Aug', 'Sep', 'Okt', 'Nov', 'Dez'];

    /** @var list<array{from: \DateTimeImmutable, to: \DateTimeImmutable, start: int, days: int, title: string}> */
    public readonly array $slots;
    public readonly int $days;
    public readonly string $unit;

    public function __construct(public readonly \DateTimeImmutable $from, public readonly \DateTimeImmutable $to)
    {
        $this->days = max(1, (int) $from->diff($to)->format('%r%a') + 1);
        $this->unit = match (true) {
            $this->days <= 62 => 'day',
            $this->days <= 190 => 'week',
            $this->days <= 5 * 366 => 'month',
            default => 'quarter',
        };
        $slots = [];
        $start = 0;
        for ($d = $from; $d <= $to; $d = $end->modify('+1 day')) {
            $end = min($to, match ($this->unit) {
                'day' => $d,
                'week' => $d->modify('+'.(7 - (int) $d->format('N')).' days'),
                'month' => $d->modify('last day of this month'),
                'quarter' => $d->setDate((int) $d->format('Y'), self::quarter($d) * 3, 1)->modify('last day of this month'),
            });
            $days = (int) $d->diff($end)->days + 1;
            $slots[] = ['from' => $d, 'to' => $end, 'start' => $start, 'days' => $days, 'title' => match ($this->unit) {
                'day' => $d->format('d.m.Y'),
                'week' => $d->format('d.m.').'–'.$end->format('d.m.Y'),
                'month' => self::MONTHS[(int) $d->format('n') - 1].' '.$d->format('Y'),
                'quarter' => 'Q'.self::quarter($d).' '.$d->format('Y'),
            }];
            $start += $days;
        }
        $this->slots = $slots;
    }

    /**
     * Zeitraum aus dem Filter; offene Enden reichen vom ersten Tag mit Daten bis heute.
     * Weit entfernte Eingaben (z. B. Jahr 0001) werden begrenzt, damit die Achse nicht endlos wird.
     */
    public static function forPeriod(?\DateTimeImmutable $from, ?\DateTimeImmutable $to, ?\DateTimeImmutable $firstData, ?\DateTimeImmutable $lastData, \DateTimeImmutable $today): ?self
    {
        $today = $today->setTime(0, 0);
        $last = max($today, $lastData ?? $today);
        $first = min($firstData ?? $today, $today);
        $from = null === $from ? $first : max($from->setTime(0, 0), $first->modify('-2 years'));
        $to = null === $to ? max($last, $from) : min($to->setTime(0, 0), $last->modify('+2 years'));

        return $from > $to ? null : new self($from, $to);
    }

    /**
     * Beschriftung unter der Achse, so viele wie nebeneinander passen.
     *
     * @return list<array{x: float, text: string}>
     */
    public function labels(ChartSize $size): array
    {
        $every = max(1, (int) ceil(\count($this->slots) / $size->labels));
        $out = [];
        $year = '';
        $lastX = -INF;
        foreach ($this->slots as $i => $s) {
            $x = $size->left + ($s['start'] + $s['days'] / 2) * $this->dayWidth($size);
            // Angebrochene erste Woche o. Ä.: lieber weglassen als überlappen
            if (0 !== $i % $every || $x - $lastX < 42) {
                continue;
            }
            $y = $s['from']->format('y');
            $suffix = $y !== $year ? ' '.$y : '';
            $out[] = ['x' => round($x, 1), 'text' => match ($this->unit) {
                'day', 'week' => $s['from']->format('d.m.'),
                'month' => self::MONTHS[(int) $s['from']->format('n') - 1].$suffix,
                'quarter' => 'Q'.self::quarter($s['from']).$suffix,
            }];
            [$year, $lastX] = [$y, $x];
        }

        return $out;
    }

    public function dayWidth(ChartSize $size): float
    {
        return ($size->width - $size->left - ChartSize::PAD) / $this->days;
    }

    private static function quarter(\DateTimeImmutable $d): int
    {
        return intdiv((int) $d->format('n') - 1, 3) + 1;
    }
}
