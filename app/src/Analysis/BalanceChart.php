<?php

declare(strict_types=1);

namespace App\Analysis;

/**
 * Kontostand als Stufenlinie, Tag für Tag.
 *
 * Gerechnet wird vom heutigen Saldo der Bank rückwärts über alle Buchungen. Das klappt auch bei Konten,
 * deren Umsätze keinen Saldo mitbringen, und für die Summe mehrerer Konten.
 */
final class BalanceChart
{
    /** @var array<string, float> Stand am Ende des Tages (Y-m-d), lückenlos vom ersten Tag bis heute */
    private array $balances = [];
    /** @var array<string, float> */
    private readonly array $changes;

    /**
     * @param float                $current Saldo heute (Summe der Konten)
     * @param array<string, float> $changes Summe der Buchungen je Tag (Y-m-d)
     */
    public function __construct(float $current, array $changes, private readonly \DateTimeImmutable $today)
    {
        $day = $today->setTime(0, 0);
        // Vordatierte Buchungen stecken noch nicht im heutigen Saldo
        $changes = array_filter($changes, static fn (string $d) => $d <= $day->format('Y-m-d'), \ARRAY_FILTER_USE_KEY);
        $this->changes = $changes;
        $first = [] === $changes ? $day->format('Y-m-d') : min(array_keys($changes));
        $balance = $current;
        for (; ($key = $day->format('Y-m-d')) >= $first; $day = $day->modify('-1 day')) {
            $this->balances[$key] = round($balance, 2);
            $balance -= $changes[$key] ?? 0.0;
        }
        $this->balances = array_reverse($this->balances, true);
    }

    public function firstDay(): \DateTimeImmutable
    {
        return new \DateTimeImmutable((string) (array_key_first($this->balances) ?? $this->today->format('Y-m-d')));
    }

    /**
     * @param list<float> $alsoShow Werte, die die Achse zusätzlich umfassen muss
     *
     * @return array<string, mixed>|null null, wenn der Stand im ganzen Zeitraum unbekannt ist (vor der ersten Buchung oder in der Zukunft)
     */
    public function build(Timeline $time, ChartSize $size, array $alsoShow = []): ?array
    {
        $dayW = $time->dayWidth($size);
        $slots = [];
        $points = []; // [x Anfang, x Ende, Stand, Tag]
        foreach ($time->slots as $s) {
            $inSlot = [];
            for ($n = 0; $n < $s['days']; ++$n) {
                $day = $s['from']->modify('+'.$n.' days')->format('Y-m-d');
                if (null !== ($value = $this->balances[$day] ?? null)) {
                    $x = $size->left + ($s['start'] + $n) * $dayW;
                    $inSlot[] = $value;
                    $points[] = [$x, $x + $dayW, $value, $day];
                }
            }
            if ([] === $inSlot) {
                continue;
            }
            [, $endX, $end, $endDay] = $points[\count($points) - 1];
            $slots[] = ['x' => round($size->left + $s['start'] * $dayW, 1), 'w' => round($s['days'] * $dayW, 1), 'title' => $s['title'], 'days' => $s['days'],
                'from' => $s['from']->format('Y-m-d'), 'to' => $s['to']->format('Y-m-d'),
                'end' => $end, 'end_day' => $endDay, 'low' => min($inSlot), 'high' => max($inSlot), 'px' => round($endX, 1)];
        }
        if ([] === $points) {
            return null;
        }

        $values = array_column($points, 2);
        $scale = Scale::withZero([...$values, ...$alsoShow]);
        $y = $size->scaleY($scale['min'], $scale['max']);
        $path = '';
        $prev = null;
        foreach ($points as [$x1, , $v]) {
            if (null === $prev) {
                $path = 'M'.round($x1, 1).' '.$y($v);
            } elseif ($v !== $prev) {
                $path .= 'H'.round($x1, 1).'V'.$y($v);
            }
            $prev = $v;
        }
        [, $endX, $end, $endDay] = $points[\count($points) - 1];
        $path .= 'H'.round($endX, 1);
        foreach ($slots as &$s) {
            $s['py'] = $y($s['end']);
        }
        unset($s);
        $firstDay = $points[0][3];
        // Veränderung gegenüber dem Stand vor dem ersten Tag, also genau die Zu- und Abgänge des Zeitraums
        $opening = $points[0][2] - ($this->changes[$firstDay] ?? 0.0);

        return ['size' => $size, 'range' => [min($values), max($values)], 'slots' => $slots, 'line' => $path, 'area' => $path.'V'.$y(0.0).'H'.round($points[0][0], 1).'Z',
            'labels' => $time->labels($size), 'ticks' => Scale::ticks($scale, $y),
            'end_x' => round($endX, 1), 'end_y' => $y($end), 'end' => $end, 'end_day' => $endDay, 'change' => round($end - $opening, 2)];
    }
}
