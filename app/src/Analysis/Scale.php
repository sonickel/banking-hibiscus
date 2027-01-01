<?php

declare(strict_types=1);

namespace App\Analysis;

/** Runde Achsenwerte für die Diagramme. */
final class Scale
{
    /**
     * Bereich für die Werte, in dem die Null immer vorkommt.
     *
     * @param list<float> $values
     *
     * @return array{min: float, max: float, ticks: list<float>}
     */
    public static function withZero(array $values): array
    {
        return self::nice(min(0.0, ...$values), max(0.0, ...$values));
    }

    /**
     * @param array{ticks: list<float>} $scale
     *
     * @return list<array{y: float, value: float, zero: bool}>
     */
    public static function ticks(array $scale, \Closure $y): array
    {
        return array_map(static fn (float $t) => ['y' => $y($t), 'value' => $t, 'zero' => 0.0 === (float) $t], $scale['ticks']);
    }

    /**
     * @return array{min: float, max: float, ticks: list<float>} Bereich auf runde Werte erweitert
     */
    public static function nice(float $min, float $max): array
    {
        if ($max - $min < 1) {
            [$min, $max] = [$min < 0 ? $min - 1 : $min, $max + 1];
        }
        $raw = ($max - $min) / 4;
        $pow = 10 ** floor(log10($raw));
        $step = $pow * 10;
        foreach ([1, 2, 2.5, 5] as $f) {
            if ($f * $pow >= $raw) {
                $step = $f * $pow;
                break;
            }
        }
        $step = max(1.0, (float) $step);
        $from = (int) floor($min / $step);
        $to = (int) ceil($max / $step);

        return ['min' => $from * $step, 'max' => $to * $step, 'ticks' => array_map(static fn (int $i) => $i * $step, range($from, $to))];
    }
}
