<?php

declare(strict_types=1);

namespace App\Receipt;

/**
 * Kategorie aus den Artikeln eines Belegs, ohne KI: Stichwörter im Artikelnamen.
 * Gewinnt die Kategorie mit dem größten Anteil am Wert (bei fehlenden Preisen: an der Anzahl), mindestens die Hälfte.
 */
final class ItemCategorizer
{
    /** Kategorie => Stichwörter (klein, Wortanfang) */
    public const KEYWORDS = [
        602 => ['jeans', 'hose', 'shirt', 't-shirt', 'hemd', 'pullover', 'pulli', 'hoodie', 'jacke', 'mantel', 'kleid', 'rock', 'socken', 'strumpf',
            'unterhose', 'boxershorts', 'slip', 'bh ', 'schuh', 'sneaker', 'stiefel', 'sandale', 'mütze', 'schal', 'handschuh', 'gürtel', 'shorts',
            'weste', 'sakko', 'anzug', 'bluse', 'leggings', 'jogginghose', 'levi', 'adidas', 'nike', 'puma', 'tommy hilfiger'],
        603 => ['ladegerät', 'kabel', 'usb', 'hdmi', 'adapter', 'kopfhörer', 'headset', 'lautsprecher', 'akku', 'powerbank', 'maus', 'tastatur',
            'monitor', 'ssd', 'festplatte', 'speicherkarte', 'sd-karte', 'router', 'smartphone', 'handy', 'tablet', 'laptop', 'notebook', 'drucker',
            'toner', 'patrone', 'webcam', 'mikrofon', 'schutzfolie', 'displayschutz', 'hülle', 'case', 'anker', 'logitech', 'samsung', 'apple',
            'raspberry', 'arduino', 'batterie', 'led', 'smart home', 'echo', 'kindle', 'fire tv'],
        604 => ['buch', 'roman', 'taschenbuch', 'gebundene ausgabe', 'kindle edition', 'hörbuch', 'blu-ray', 'dvd', 'cd', 'vinyl', 'zeitschrift'],
        606 => ['schraube', 'dübel', 'bohrer', 'bohrschrauber', 'akkuschrauber', 'säge', 'werkzeug', 'zange', 'hammer', 'bit-set', 'bits', 'kleber',
            'silikon', 'farbe', 'pinsel', 'garten', 'pflanze', 'erde', 'dünger', 'rasen', 'schlauch', 'bosch', 'makita', 'einhell', 'wera'],
        204 => ['küche', 'seifenspender', 'desinfektionsspender', 'pfanne', 'topf', 'messer', 'teller', 'tasse', 'glas', 'handtuch', 'bettwäsche', 'kissen', 'decke', 'lampe', 'regal',
            'aufbewahrung', 'staubsauger', 'wasserkocher', 'kaffeemaschine', 'filter', 'spülmaschine', 'waschmittel', 'müllbeutel', 'vorhang'],
        502 => ['zahnbürste', 'zahnpasta', 'shampoo', 'duschgel', 'deo', 'creme', 'rasierer', 'rasierklinge', 'sonnencreme', 'aufsteckbürsten', 'oral-b', 'sonicare'],
        901 => ['tabletten', 'nasenspray', 'pflaster', 'vitamin', 'apotheke', 'medikament'],
        1002 => ['lego', 'puzzle', 'spiel', 'brettspiel', 'modellbau', 'angel', 'fahrrad', 'camping'],
    ];

    /** @param list<array{name: string, qty: int, price: ?float}> $items */
    public static function categorize(array $items): ?int
    {
        $weights = [];
        $total = 0.0;
        foreach ($items as $item) {
            $weight = null !== $item['price'] ? abs($item['price']) * max(1, $item['qty']) : 1.0;
            $total += $weight;
            $cat = self::forName($item['name']);
            if (null !== $cat) {
                $weights[$cat] = ($weights[$cat] ?? 0) + $weight;
            }
        }
        if ([] === $weights || $total <= 0) {
            return null;
        }
        arsort($weights);
        $best = array_key_first($weights);

        return $weights[$best] / $total >= 0.5 ? $best : null;
    }

    public static function forName(string $name): ?int
    {
        $n = ' '.mb_strtolower($name).' ';
        $best = null;
        $bestPos = PHP_INT_MAX;
        foreach (self::KEYWORDS as $cat => $words) {
            foreach ($words as $w) {
                // Wortanfang; das früheste Stichwort im Namen zählt (meist das Produkt, nicht das Zubehör)
                if (preg_match('/[^\pL\pN]'.preg_quote($w, '/').'/u', $n, $m, PREG_OFFSET_CAPTURE) && $m[0][1] < $bestPos) {
                    $best = $cat;
                    $bestPos = $m[0][1];
                }
            }
        }

        return $best;
    }
}
