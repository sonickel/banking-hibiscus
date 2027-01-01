<?php

declare(strict_types=1);

namespace App\Analysis;

/** Runde Achsenwerte für die Diagramme. */
final class Scale
{
    /**
     * @return array{min: float, max: float, ticks: list<float>} Bereich auf runde Werte erweitert
     */
    public static function nice(float $min, float $max): array
    {
        if ($max - $min < 1) {
            [$min, $max] = [$min - 1, $max + 1];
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
