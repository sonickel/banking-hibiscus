<?php

declare(strict_types=1);

namespace App\Analysis;

/** Kontostand (Linie) und Zu-/Abgänge (Balken) in einer Grafik, mit einer gemeinsamen Euro-Achse. */
final class CombinedChart
{
    /**
     * @param array<string, array{income: float, expense: float}> $daily
     *
     * @return array{balance: array<string, mixed>, flow: array<string, mixed>}|null null, wenn eins von beiden fehlt
     */
    public static function build(Timeline $time, ChartSize $size, BalanceChart $balance, array $daily): ?array
    {
        $b = $balance->build($time, $size);
        $f = FlowChart::build($time, $size, $daily);
        if (null === $b || null === $f) {
            return null;
        }
        // Zweiter Durchgang mit dem Wertebereich des jeweils anderen: dieselbe Skala für beide
        $values = [...$b['range'], ...$f['range']];
        $b = $balance->build($time, $size, $values) ?? $b;
        $f = FlowChart::build($time, $size, $daily, $values) ?? $f;
        $slots = array_column($b['slots'], null, 'from');
        foreach ($f['bars'] as &$bar) {
            $bar['balance'] = $slots[$bar['from']] ?? null;
        }
        unset($bar);

        return ['balance' => $b, 'flow' => $f];
    }
}
