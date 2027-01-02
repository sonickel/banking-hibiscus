<?php

declare(strict_types=1);

namespace App\Category;

/**
 * Zerlegt eine Buchung in ihre Teile. Ein Teilbetrag ohne eigene Kategorie oder ohne eigenen Topf
 * übernimmt beides von der Buchung; der nicht aufgeteilte Rest zählt ebenfalls zur Buchung.
 */
final class TxParts
{
    /**
     * @param list<array{category_id: ?int, pot_id: ?int, amount: string|float}> $splits
     *
     * @return list<array{category: ?int, pot: ?int, amount: float}> Beträge mit dem Vorzeichen der Buchung
     */
    public static function resolve(float $amount, ?int $category, ?int $pot, array $splits): array
    {
        $sign = $amount < 0 ? -1 : 1;
        $rest = (int) round(abs($amount) * 100);
        $parts = [];
        foreach ($splits as $s) {
            $cents = min($rest, (int) round(abs((float) $s['amount']) * 100));
            if ($cents <= 0) {
                continue;
            }
            $rest -= $cents;
            $parts[] = ['category' => $s['category_id'] ?? $category, 'pot' => $s['pot_id'] ?? $pot, 'amount' => $sign * $cents / 100.0];
        }
        if ($rest > 0) {
            $parts[] = ['category' => $category, 'pot' => $pot, 'amount' => $sign * $rest / 100.0];
        }

        return $parts;
    }
}
