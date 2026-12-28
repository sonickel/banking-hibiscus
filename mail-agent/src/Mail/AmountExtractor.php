<?php

declare(strict_types=1);

namespace MailAgent\Mail;

/** Findet Geldbeträge in Text: "1.234,56", "43,64 €", "EUR 12,90", "€12.34", "12.34 EUR". Ergebnis in Cent. */
final class AmountExtractor
{
    private const MAX = 300;

    /** @return list<int> eindeutige Beträge in Cent (positiv) */
    public static function cents(string $text): array
    {
        $found = [];
        // Deutsches Format mit Komma: 43,64 / 1.234,56 (mit oder ohne Währung)
        if (preg_match_all('/(?<![\d.,])(\d{1,3}(?:\.\d{3})+|\d{1,7}),(\d{2})(?![\d,])/u', $text, $m, PREG_SET_ORDER)) {
            foreach ($m as $x) {
                $found[] = (int) str_replace('.', '', $x[1]) * 100 + (int) $x[2];
            }
        }
        // Punkt als Dezimaltrenner nur mit Währung direkt davor oder danach: €12.34, EUR 12.34, 12.34 €, 1,234.56 USD
        $num = '(\d{1,3}(?:,\d{3})+|\d{1,7})\.(\d{2})(?![\d.])';
        if (preg_match_all('/(?:€|EUR|USD|\$)\s?'.$num.'|(?<![\d.,])'.$num.'\s?(?:€|EUR|USD)/u', $text, $m, PREG_SET_ORDER)) {
            foreach ($m as $x) {
                [$int, $dec] = '' !== ($x[1] ?? '') ? [$x[1], $x[2]] : [$x[3], $x[4]];
                $found[] = (int) str_replace(',', '', $int) * 100 + (int) $dec;
            }
        }
        $found = array_values(array_unique(array_filter($found, static fn (int $c) => $c > 0)));

        return \array_slice($found, 0, self::MAX);
    }

    /** Für die Suche in SQLite: ",4364,12990," */
    public static function encode(array $cents): string
    {
        return [] === $cents ? '' : ','.implode(',', $cents).',';
    }
}
