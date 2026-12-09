<?php

declare(strict_types=1);

namespace App\Analysis;

/**
 * Zu- und Abgänge je Monat als Balken, dazu eine Linie für den Stand.
 * Bei einem Konto ist der Stand der Kontostand am Monatsende, sonst die laufende Summe der gefilterten Umsätze.
 */
final class FlowChart
{
    private const MAX_MONTHS = 36;
    private const MONTHS = ['Jan', 'Feb', 'Mär', 'Apr', 'Mai', 'Jun', 'Jul', 'Aug', 'Sep', 'Okt', 'Nov', 'Dez'];

    /**
     * @param list<array{ym: string, income: float, expense: float, saldo: ?float}> $monthly
     *
     * @return array<string, mixed>|null
     */
    public static function build(array $monthly, bool $realBalance): ?array
    {
        if (\count($monthly) < 2) {
            return null;
        }
        // Ohne Saldo-Angaben von der Bank (z. B. Darlehen): laufende Summe statt Kontostand
        if ($realBalance && [] === array_filter($monthly, static fn (array $r) => null !== $r['saldo'])) {
            $realBalance = false;
        }
        // Lücken (Monate ohne Umsatz) auffüllen, damit die Zeitachse stimmt
        $byYm = array_column($monthly, null, 'ym');
        $rows = [];
        $running = 0.0;
        $last = null;
        $month = new \DateTimeImmutable($monthly[0]['ym'].'-01');
        $end = new \DateTimeImmutable($monthly[\count($monthly) - 1]['ym'].'-01');
        while ($month <= $end) {
            $ym = $month->format('Y-m');
            $r = $byYm[$ym] ?? ['income' => 0.0, 'expense' => 0.0, 'saldo' => null];
            $running += $r['income'] + $r['expense'];
            $last = $realBalance ? ($r['saldo'] ?? $last) : $running;
            $rows[] = ['month' => $month, 'income' => $r['income'], 'expense' => $r['expense'], 'balance' => $last];
            $month = $month->modify('+1 month');
        }
        $rows = \array_slice($rows, -self::MAX_MONTHS);

        [$w, $h, $pad] = [1000, 200, 10];
        $mid = $h / 2;
        $maxFlow = max(1.0, ...array_map(static fn (array $r) => max($r['income'], abs($r['expense'])), $rows));
        $balances = array_values(array_filter(array_column($rows, 'balance'), static fn ($b) => null !== $b));
        [$bMin, $bMax] = [] === $balances ? [0.0, 1.0] : [min($balances), max($balances)];
        if ($bMax - $bMin < 1) {
            [$bMin, $bMax] = [$bMin - 1, $bMax + 1];
        }
        $slot = ($w - 2 * $pad) / \count($rows);
        $every = (int) ceil(\count($rows) / 12);
        $bars = [];
        $line = [];
        foreach ($rows as $i => $r) {
            $x = $pad + $i * $slot;
            $inH = $r['income'] / $maxFlow * ($mid - $pad);
            $outH = abs($r['expense']) / $maxFlow * ($mid - $pad);
            $m = (int) $r['month']->format('n');
            $bars[] = [
                'x' => round($x + $slot * 0.18, 1), 'w' => round($slot * 0.64, 1),
                'in_y' => round($mid - $inH, 1), 'in_h' => round($inH, 1), 'out_y' => $mid, 'out_h' => round($outH, 1),
                'cx' => round($x + $slot / 2, 1),
                'label' => 0 === $i % $every ? self::MONTHS[$m - 1].(1 === $m || 0 === $i ? ' '.$r['month']->format('y') : '') : '',
                'title' => self::MONTHS[$m - 1].' '.$r['month']->format('Y'),
                'income' => $r['income'], 'expense' => $r['expense'], 'balance' => $r['balance'],
            ];
            if (null !== $r['balance']) {
                $line[] = round($x + $slot / 2, 1).','.round($pad + (1 - ($r['balance'] - $bMin) / ($bMax - $bMin)) * ($h - 2 * $pad), 1);
            }
        }

        return ['w' => $w, 'h' => $h, 'mid' => $mid, 'bars' => $bars, 'line' => implode(' ', $line), 'real_balance' => $realBalance];
    }
}
