<?php

declare(strict_types=1);

namespace App\Analysis;

/** Zu- und Abgänge als Balken je Abschnitt der Zeitachse. */
final class FlowChart
{
    /**
     * @param array<string, array{income: float, expense: float}> $daily Summen je Tag (Y-m-d)
     * @param list<float> $alsoShow Werte, die die Achse zusätzlich umfassen muss
     *
     * @return array<string, mixed>|null null, wenn es in dem Zeitraum keine Umsätze gibt
     */
    public static function build(Timeline $time, ChartSize $size, array $daily, array $alsoShow = []): ?array
    {
        $rows = [];
        foreach ($time->slots as $s) {
            [$from, $to] = [$s['from']->format('Y-m-d'), $s['to']->format('Y-m-d')];
            $s += ['income' => 0.0, 'expense' => 0.0];
            foreach ($daily as $day => $sums) {
                if ($day >= $from && $day <= $to) {
                    $s['income'] += $sums['income'];
                    $s['expense'] += $sums['expense'];
                }
            }
            $rows[] = $s;
        }
        $income = (float) array_sum(array_column($rows, 'income'));
        $expense = (float) array_sum(array_column($rows, 'expense'));
        if (0.0 === $income && 0.0 === $expense) {
            return null;
        }
        $values = [...array_column($rows, 'income'), ...array_column($rows, 'expense')];
        $scale = Scale::withZero([...$values, ...$alsoShow]);
        $y = $size->scaleY($scale['min'], $scale['max']);
        $zero = $y(0.0);
        $dayW = $time->dayWidth($size);
        $bars = [];
        foreach ($rows as $r) {
            [$x, $w] = [$size->left + $r['start'] * $dayW, $r['days'] * $dayW];
            $barW = min(48.0, $w * 0.7);
            $bars[] = [
                'x' => round($x, 1), 'w' => round($w, 1), 'bar_x' => round($x + ($w - $barW) / 2, 1), 'bar_w' => round($barW, 1),
                'in_y' => $y($r['income']), 'in_h' => round($zero - $y($r['income']), 1), 'out_y' => $zero, 'out_h' => round($y($r['expense']) - $zero, 1),
                'title' => $r['title'], 'income' => $r['income'], 'expense' => $r['expense'],
                'from' => $r['from']->format('Y-m-d'), 'to' => $r['to']->format('Y-m-d'),
            ];
        }

        return ['size' => $size, 'range' => [min($values), max($values)], 'bars' => $bars, 'income' => $income, 'expense' => $expense,
            'labels' => $time->labels($size), 'ticks' => Scale::ticks($scale, $y)];
    }
}
