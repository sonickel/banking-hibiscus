<?php

declare(strict_types=1);

namespace App\Analysis;

/**
 * Zu- und Abgänge als Balken je Monat oder Tag. Die Abschnitte (Slots) teilt sich das Diagramm
 * mit BalanceChart, damit beide genau untereinander passen.
 */
final class FlowChart
{
    public const WIDTH = 600;
    public const HEIGHT = 180;
    public const PAD = 8;
    /** Platz links für die Beträge an der Achse */
    public const LEFT = 60;

    private const MAX_MONTHS = 36;
    private const MONTHS = ['Jan', 'Feb', 'Mär', 'Apr', 'Mai', 'Jun', 'Jul', 'Aug', 'Sep', 'Okt', 'Nov', 'Dez'];

    /**
     * Langfristig: je Monat, höchstens die letzten 36 Monate.
     *
     * @return list<array{key: string, from: \DateTimeImmutable, to: \DateTimeImmutable, label: string, title: string}>
     */
    public static function monthSlots(\DateTimeImmutable $first, \DateTimeImmutable $last): array
    {
        $slots = [];
        for ($d = $first->modify('first day of this month')->setTime(0, 0); $d <= $last; $d = $d->modify('+1 month')) {
            $slots[] = ['key' => $d->format('Y-m'), 'from' => $d, 'to' => $d->modify('last day of this month'), 'label' => '',
                'title' => self::MONTHS[(int) $d->format('n') - 1].' '.$d->format('Y')];
        }
        $slots = \array_slice($slots, -self::MAX_MONTHS);
        $every = (int) ceil(\count($slots) / 9);
        $year = '';
        foreach ($slots as $i => &$s) {
            if (0 !== $i % $every) {
                continue;
            }
            // Jahr nur an der ersten Beschriftung eines Jahres
            $y = $s['from']->format('y');
            $s['label'] = self::MONTHS[(int) $s['from']->format('n') - 1].($y !== $year ? ' '.$y : '');
            $year = $y;
        }
        unset($s);

        return $slots;
    }

    /** @return list<array{key: string, from: \DateTimeImmutable, to: \DateTimeImmutable, label: string, title: string}> die letzten 30 Tage */
    public static function daySlots(\DateTimeImmutable $today): array
    {
        $slots = [];
        for ($i = 0; $i < 30; ++$i) {
            $d = $today->setTime(0, 0)->modify('-'.(29 - $i).' days');
            $slots[] = ['key' => $d->format('Y-m-d'), 'from' => $d, 'to' => $d,
                'label' => 0 === $i % 5 || 29 === $i ? $d->format('d.m.') : '', 'title' => $d->format('d.m.Y')];
        }

        return $slots;
    }

    public static function isSelected(array $slot, ?\DateTimeImmutable $from, ?\DateTimeImmutable $to): bool
    {
        // markiert, wenn der gewählte Zeitraum genau diesen Abschnitt trifft
        return null !== $from && null !== $to && $from->format('Y-m-d') === $slot['from']->format('Y-m-d') && $to->format('Y-m-d') === $slot['to']->format('Y-m-d');
    }

    /**
     * @param list<array<string, mixed>>                          $slots siehe monthSlots(), daySlots()
     * @param array<string, array{income: float, expense: float}> $byKey Summen je Monat (Y-m) bzw. Tag (Y-m-d)
     *
     * @return array<string, mixed>|null null, wenn es in dem Zeitraum keine Umsätze gibt
     */
    public static function build(array $slots, array $byKey, ?\DateTimeImmutable $selFrom = null, ?\DateTimeImmutable $selTo = null): ?array
    {
        $rows = array_map(static fn (array $s) => $s + ['income' => (float) ($byKey[$s['key']]['income'] ?? 0), 'expense' => (float) ($byKey[$s['key']]['expense'] ?? 0)], $slots);
        $income = array_sum(array_column($rows, 'income'));
        $expense = array_sum(array_column($rows, 'expense'));
        if (0.0 === (float) $income && 0.0 === (float) $expense) {
            return null;
        }
        [$w, $h, $pad, $left] = [self::WIDTH, self::HEIGHT, self::PAD, self::LEFT];
        $scale = Scale::nice((float) min(array_column($rows, 'expense')), (float) max(array_column($rows, 'income')));
        $y = static fn (float $v) => round($pad + ($scale['max'] - $v) / ($scale['max'] - $scale['min']) * ($h - 2 * $pad), 1);
        $zero = $y(0.0);
        $slotW = ($w - $pad - $left) / \count($rows);
        $bars = [];
        foreach ($rows as $i => $r) {
            $x = $left + $i * $slotW;
            $bars[] = [
                'x' => round($x, 1), 'w' => round($slotW, 1), 'bar_x' => round($x + $slotW * 0.15, 1), 'bar_w' => round($slotW * 0.7, 1),
                'in_y' => $y($r['income']), 'in_h' => round($zero - $y($r['income']), 1), 'out_y' => $zero, 'out_h' => round($y($r['expense']) - $zero, 1),
                'cx' => round($x + $slotW / 2, 1), 'label' => $r['label'], 'title' => $r['title'], 'income' => $r['income'], 'expense' => $r['expense'],
                'from' => $r['from']->format('Y-m-d'), 'to' => $r['to']->format('Y-m-d'), 'sel' => self::isSelected($r, $selFrom, $selTo),
            ];
        }

        return ['w' => $w, 'h' => $h, 'left' => $left, 'bars' => $bars, 'income' => $income, 'expense' => $expense,
            'ticks' => array_map(static fn (float $t) => ['y' => $y($t), 'value' => $t, 'zero' => 0.0 === (float) $t], $scale['ticks'])];
    }
}
