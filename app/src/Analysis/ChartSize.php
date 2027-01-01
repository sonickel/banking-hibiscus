<?php

declare(strict_types=1);

namespace App\Analysis;

/** Maße eines Diagramms in SVG-Einheiten: breit für den PC, schmal fürs Handy (sonst wird die Schrift zu klein). */
final class ChartSize
{
    public const PAD = 10;

    private function __construct(
        public readonly string $name,
        public readonly int $width,
        public readonly int $height,
        /** Platz links für die Beträge an der Achse */
        public readonly int $left,
        /** höchstens so viele Beschriftungen unter der Achse */
        public readonly int $labels,
    ) {
    }

    /** @return list<self> */
    public static function all(): array
    {
        return [new self('wide', 1000, 210, 62, 15), new self('narrow', 420, 220, 62, 6)];
    }

    /** @return \Closure(float): float Betrag → y-Koordinate */
    public function scaleY(float $min, float $max): \Closure
    {
        return fn (float $v): float => round(self::PAD + ($max - $v) / ($max - $min) * ($this->height - 2 * self::PAD), 1);
    }
}
