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

    /**
     * @param float                $current Saldo heute (Summe der Konten)
     * @param array<string, float> $changes Summe der Buchungen je Tag (Y-m-d)
     */
    public function __construct(float $current, array $changes, private readonly \DateTimeImmutable $today)
    {
        $day = $today->setTime(0, 0);
        // Vordatierte Buchungen stecken noch nicht im heutigen Saldo
        $changes = array_filter($changes, static fn (string $d) => $d <= $day->format('Y-m-d'), \ARRAY_FILTER_USE_KEY);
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
     * @param list<array{from: \DateTimeImmutable, to: \DateTimeImmutable, label: string, title: string}> $slots siehe FlowChart::monthSlots(), daySlots()
     *
     * @return array<string, mixed>|null
     */
    public function build(array $slots, ?\DateTimeImmutable $selFrom = null, ?\DateTimeImmutable $selTo = null): ?array
    {
        if ([] === $slots) {
            return null;
        }
        [$w, $h, $pad, $left] = [FlowChart::WIDTH, FlowChart::HEIGHT, FlowChart::PAD, FlowChart::LEFT];
        $slotW = ($w - $pad - $left) / \count($slots);

        $out = [];
        $points = []; // [x Anfang, x Ende, Stand] je Tag
        foreach ($slots as $i => $s) {
            $x = $left + $i * $slotW;
            $days = (int) $s['from']->diff($s['to'])->days + 1;
            $inSlot = [];
            for ($n = 0; $n < $days; ++$n) {
                $value = $this->balances[$s['from']->modify('+'.$n.' days')->format('Y-m-d')] ?? null;
                if (null !== $value) {
                    $inSlot[] = $value;
                    $points[] = [$x + $n * $slotW / $days, $x + ($n + 1) * $slotW / $days, $value];
                }
            }
            $out[] = ['x' => round($x, 1), 'w' => round($slotW, 1), 'cx' => round($x + $slotW / 2, 1), 'label' => $s['label'], 'title' => $s['title'],
                'from' => $s['from']->format('Y-m-d'), 'to' => $s['to']->format('Y-m-d'), 'sel' => FlowChart::isSelected($s, $selFrom, $selTo),
                'days' => $days, 'end' => [] === $inSlot ? null : $inSlot[\count($inSlot) - 1],
                'low' => [] === $inSlot ? null : min($inSlot), 'high' => [] === $inSlot ? null : max($inSlot),
                'px' => [] === $inSlot ? null : round($points[\count($points) - 1][1], 1)];
        }
        if ([] === $points) {
            return null;
        }

        $values = array_column($points, 2);
        [$min, $max] = [min($values), max($values)];
        // Die Null gehört ins Bild (Konto im Minus?), außer der Stand liegt weit davon weg, z. B. bei einem Darlehen
        if ($min > 0 && $min < 0.6 * $max) {
            $min = 0.0;
        } elseif ($max < 0 && $max > 0.6 * $min) {
            $max = 0.0;
        }
        $scale = Scale::nice($min, $max);
        $y = static fn (float $v) => round($pad + ($scale['max'] - $v) / ($scale['max'] - $scale['min']) * ($h - 2 * $pad), 1);

        $path = '';
        $prev = null;
        foreach ($points as [$x1, $x2, $v]) {
            if (null === $prev) {
                $path = 'M'.round($x1, 1).' '.$y($v);
            } elseif ($v !== $prev) {
                $path .= 'H'.round($x1, 1).'V'.$y($v);
            }
            $prev = $v;
        }
        $x0 = round($points[0][0], 1);
        $xEnd = round($points[\count($points) - 1][1], 1);
        $path .= 'H'.$xEnd;
        $hasZero = $scale['min'] <= 0 && $scale['max'] >= 0;
        foreach ($out as &$s) {
            $s['py'] = null === $s['end'] ? null : $y($s['end']);
        }
        unset($s);

        return ['w' => $w, 'h' => $h, 'left' => $left, 'slots' => $out, 'line' => $path,
            'area' => $hasZero ? $path.'V'.$y(0.0).'H'.$x0.'Z' : null,
            'ticks' => array_map(static fn (float $t) => ['y' => $y($t), 'value' => $t, 'zero' => 0.0 === (float) $t], $scale['ticks']),
            'end_x' => $xEnd, 'end_y' => $y((float) $prev), 'current' => $prev,
            'change' => round($prev - $values[0], 2), 'since' => max($slots[0]['from'], $this->firstDay())];
    }
}
