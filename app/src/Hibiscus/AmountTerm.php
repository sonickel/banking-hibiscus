<?php

namespace App\Hibiscus;

/**
 * Erkennt Beträge in der Stichwortsuche.
 *
 *  44,90 | 44.90 | 1.234,56 | 44,90€  genau dieser Betrag (Ein- oder Ausgang)
 *  -44,90 | +44,90                    nur Ausgang bzw. nur Eingang
 *  44                                 44,00 bis 44,99 (oder der Text "44")
 *  >100 | >=100 | <50 | <=50          Betrag größer/kleiner
 *  100-200 | 100..200                 Betrag von bis
 *
 * Bereiche gelten für den Betrag ohne Vorzeichen; Grenzen in Euro, inklusive.
 */
final class AmountTerm
{
    private const NUMBER = '(\d{1,3}(?:\.\d{3})+(?:,\d{1,2})?|\d+(?:[.,]\d{1,2})?)';

    /**
     * @param float|null $min  untere Grenze (inklusive)
     * @param float|null $max  obere Grenze (inklusive)
     * @param int        $sign 1 = nur Eingänge, -1 = nur Ausgänge, 0 = beides
     * @param bool       $alsoText ob das Wort zusätzlich als Text gesucht wird
     */
    private function __construct(
        public readonly ?float $min,
        public readonly ?float $max,
        public readonly int $sign,
        public readonly bool $alsoText,
    ) {
    }

    public static function parse(string $word): ?self
    {
        $w = str_replace(['€', 'EUR', 'eur', ' '], '', $word);
        $n = self::NUMBER;

        if (preg_match('/^(>=?|<=?)'.$n.'$/u', $w, $m)) {
            $v = self::number($m[2]);

            return match ($m[1]) {
                '>' => new self($v + 0.01, null, 0, false),
                '>=' => new self($v, null, 0, false),
                '<' => new self(0.0, $v - 0.01, 0, false),
                default => new self(0.0, $v, 0, false),
            };
        }
        if (preg_match('/^'.$n.'(?:-|\.\.)'.$n.'$/u', $w, $m)) {
            [$a, $b] = [self::number($m[1]), self::number($m[2])];

            return new self(min($a, $b), max($a, $b), 0, false);
        }
        if (preg_match('/^([+-]?)'.$n.'$/u', $w, $m)) {
            $sign = match ($m[1]) { '+' => 1, '-' => -1, default => 0 };
            $v = self::number($m[2]);
            $whole = 1 === preg_match('/^\d+$/', $m[2]);

            return new self($v, $whole ? $v + 0.99 : $v, $sign, 0 === $sign);
        }

        return null;
    }

    private static function number(string $s): float
    {
        if (str_contains($s, ',')) {
            $s = str_replace(['.', ','], ['', '.'], $s);
        } elseif (preg_match('/^\d{1,3}(\.\d{3})+$/', $s)) {
            $s = str_replace('.', '', $s);
        }

        return (float) $s;
    }
}
