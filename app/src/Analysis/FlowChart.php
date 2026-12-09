<?php

declare(strict_types=1);

namespace App\Analysis;

/**
 * Zu- und Abgänge als Balken, dazu eine Linie für den Stand.
 * Bei einem Konto ist der Stand der Kontostand, sonst die laufende Summe der gefilterten Umsätze.
 */
final class FlowChart
{
    private const MAX_MONTHS = 36;
    private const MONTHS = ['Jan', 'Feb', 'Mär', 'Apr', 'Mai', 'Jun', 'Jul', 'Aug', 'Sep', 'Okt', 'Nov', 'Dez'];

    /**
     * Langfristig: je Monat, höchstens 36 Monate.
     *
     * @param list<array{ym: string, income: float, expense: float, saldo: ?float}> $monthly
     *
     * @return array<string, mixed>|null
     */
    public static function months(array $monthly, bool $realBalance, ?\DateTimeImmutable $selFrom = null, ?\DateTimeImmutable $selTo = null): ?array
    {
        if (\count($monthly) < 2) {
            return null;
        }
        $byKey = array_column($monthly, null, 'ym');
        $start = new \DateTimeImmutable($monthly[0]['ym'].'-01');
        $end = new \DateTimeImmutable($monthly[\count($monthly) - 1]['ym'].'-01');
        $rows = self::fill($byKey, $start, $end, '+1 month', 'Y-m', $realBalance);
        $rows = \array_slice($rows, -self::MAX_MONTHS);
        $every = (int) ceil(\count($rows) / 9);
        foreach ($rows as $i => &$r) {
            $m = (int) $r['date']->format('n');
            $r['label'] = 0 === $i % $every ? self::MONTHS[$m - 1].(1 === $m || 0 === $i ? ' '.$r['date']->format('y') : '') : '';
            $r['title'] = self::MONTHS[$m - 1].' '.$r['date']->format('Y');
            $r['from'] = $r['date'];
            $r['to'] = $r['date']->modify('last day of this month');
        }
        unset($r);

        return self::geometry($rows, $realBalance, $selFrom, $selTo);
    }

    /**
     * Die letzten 30 Tage, je Tag.
     *
     * @param list<array{d: string, income: float, expense: float, saldo: ?float}> $daily
     *
     * @return array<string, mixed>|null
     */
    public static function days(array $daily, bool $realBalance, \DateTimeImmutable $today, ?\DateTimeImmutable $selFrom = null, ?\DateTimeImmutable $selTo = null): ?array
    {
        if ([] === $daily) {
            return null;
        }
        $byKey = array_column($daily, null, 'd');
        $rows = self::fill($byKey, $today->modify('-29 days')->setTime(0, 0), $today->setTime(0, 0), '+1 day', 'Y-m-d', $realBalance);
        foreach ($rows as $i => &$r) {
            $r['label'] = 0 === $i % 5 || 29 === $i ? $r['date']->format('d.m.') : '';
            $r['title'] = $r['date']->format('d.m.Y');
            $r['from'] = $r['to'] = $r['date'];
        }
        unset($r);

        return self::geometry($rows, $realBalance, $selFrom, $selTo);
    }

    /** @return list<array{date: \DateTimeImmutable, income: float, expense: float, balance: ?float}> Lücken aufgefüllt */
    private static function fill(array $byKey, \DateTimeImmutable $start, \DateTimeImmutable $end, string $step, string $fmt, bool &$realBalance): array
    {
        // Ohne Saldo-Angaben der Bank (z. B. Darlehen): laufende Summe statt Kontostand
        if ($realBalance && [] === array_filter($byKey, static fn (array $r) => null !== $r['saldo'])) {
            $realBalance = false;
        }
        $rows = [];
        $running = 0.0;
        $last = null;
        for ($d = $start; $d <= $end; $d = $d->modify($step)) {
            $r = $byKey[$d->format($fmt)] ?? ['income' => 0.0, 'expense' => 0.0, 'saldo' => null];
            $running += $r['income'] + $r['expense'];
            $last = $realBalance ? ($r['saldo'] ?? $last) : $running;
            $rows[] = ['date' => $d, 'income' => $r['income'], 'expense' => $r['expense'], 'balance' => $last];
        }

        return $rows;
    }

    private static function geometry(array $rows, bool $realBalance, ?\DateTimeImmutable $selFrom, ?\DateTimeImmutable $selTo): array
    {
        [$w, $h, $pad] = [600, 180, 8];
        $mid = $h / 2;
        $maxFlow = max(1.0, ...array_map(static fn (array $r) => max($r['income'], abs($r['expense'])), $rows));
        $balances = array_values(array_filter(array_column($rows, 'balance'), static fn ($b) => null !== $b));
        [$bMin, $bMax] = [] === $balances ? [0.0, 1.0] : [min($balances), max($balances)];
        if ($bMax - $bMin < 1) {
            [$bMin, $bMax] = [$bMin - 1, $bMax + 1];
        }
        $slot = ($w - 2 * $pad) / \count($rows);
        $bars = [];
        $line = [];
        foreach ($rows as $i => $r) {
            $x = $pad + $i * $slot;
            $inH = $r['income'] / $maxFlow * ($mid - $pad);
            $outH = abs($r['expense']) / $maxFlow * ($mid - $pad);
            $bars[] = [
                'x' => round($x + $slot * 0.15, 1), 'w' => round($slot * 0.7, 1),
                'in_y' => round($mid - $inH, 1), 'in_h' => round($inH, 1), 'out_y' => $mid, 'out_h' => round($outH, 1),
                'cx' => round($x + $slot / 2, 1), 'label' => $r['label'], 'title' => $r['title'],
                'income' => $r['income'], 'expense' => $r['expense'], 'balance' => $r['balance'],
                'from' => $r['from']->format('Y-m-d'), 'to' => $r['to']->format('Y-m-d'),
                // markiert, wenn der gewählte Zeitraum genau diesen Balken trifft
                'sel' => null !== $selFrom && null !== $selTo && $selFrom->format('Y-m-d') === $r['from']->format('Y-m-d') && $selTo->format('Y-m-d') === $r['to']->format('Y-m-d'),
            ];
            if (null !== $r['balance']) {
                $line[] = round($x + $slot / 2, 1).','.round($pad + (1 - ($r['balance'] - $bMin) / ($bMax - $bMin)) * ($h - 2 * $pad), 1);
            }
        }

        return ['w' => $w, 'h' => $h, 'mid' => $mid, 'bars' => $bars, 'line' => implode(' ', $line), 'real_balance' => $realBalance,
            'income' => array_sum(array_column($rows, 'income')), 'expense' => array_sum(array_column($rows, 'expense'))];
    }
}
