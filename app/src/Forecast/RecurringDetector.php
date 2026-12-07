<?php

declare(strict_types=1);

namespace App\Forecast;

/**
 * Erkennt wiederkehrende Zahlungen (Gehalt, Miete, Versicherungen, Abos …) ohne KI:
 * gleicher Gegenpartner, gleiche Richtung, regelmäßiger Abstand.
 */
final class RecurringDetector
{
    /** Rhythmus => [Tage, Toleranz in Tagen, Monate] */
    public const INTERVALS = [
        'weekly' => [7, 2, 0],
        'monthly' => [30.4, 6, 1],
        'quarterly' => [91.3, 14, 3],
        'halfyearly' => [182.6, 21, 6],
        'yearly' => [365.2, 30, 12],
    ];

    public const LABELS = [
        'weekly' => 'wöchentlich', 'monthly' => 'monatlich', 'quarterly' => 'vierteljährlich',
        'halfyearly' => 'halbjährlich', 'yearly' => 'jährlich',
    ];

    /** Zahlungsdienste: Hier unterscheidet erst der Verwendungszweck den eigentlichen Händler. */
    private const AGGREGATORS = '/paypal|klarna|google|apple|stripe|adyen|amazon payments|sumup|mollie/i';

    private const MONTHS = '/\b(januar|februar|märz|maerz|april|mai|juni|juli|august|september|oktober|november|dezember|jan|feb|mär|apr|jun|jul|aug|sep|sept|okt|nov|dez)\b/u';

    /**
     * @param list<array{id: int, datum: string, betrag: float, empfaenger_name: ?string, empfaenger_konto: ?string, zweck_full: string, category_id?: ?int}> $transactions
     *
     * @return list<array<string, mixed>> erkannte Serien, nach Betrag sortiert
     */
    public static function detect(array $transactions, \DateTimeImmutable $today): array
    {
        $groups = [];
        foreach ($transactions as $t) {
            $groups[self::key($t)][] = $t;
        }

        $out = [];
        foreach ($groups as $key => $items) {
            usort($items, static fn (array $a, array $b) => strcmp($a['datum'], $b['datum']));
            if (\count($items) < 2) {
                continue;
            }
            $series = self::analyse($key, $items, $today);
            if (null !== $series) {
                $out[] = $series;
            }
        }
        usort($out, static fn (array $a, array $b) => abs($b['monthly']) <=> abs($a['monthly']));

        return $out;
    }

    /** @param array{betrag: float, empfaenger_name: ?string, empfaenger_konto: ?string, zweck_full: string} $t */
    public static function key(array $t): string
    {
        $iban = strtoupper((string) preg_replace('/\s+/', '', (string) ($t['empfaenger_konto'] ?? '')));
        $name = mb_strtolower(trim((string) preg_replace('/\s+/', ' ', (string) ($t['empfaenger_name'] ?? ''))));
        $who = '' !== $iban ? $iban : $name;
        $sign = $t['betrag'] < 0 ? '-' : '+';
        if ('' === $who || preg_match(self::AGGREGATORS, $name.' '.$who)) {
            $who .= '|'.self::purposeSignature($t['zweck_full']);
        }

        return $sign.$who;
    }

    /** Verwendungszweck ohne Zahlen, Monatsnamen und Satzzeichen: "Netflix.com Abo 11/2026" → "netflix com abo" */
    public static function purposeSignature(string $purpose): string
    {
        $p = mb_strtolower($purpose);
        $p = (string) preg_replace(self::MONTHS, ' ', $p);
        $p = (string) preg_replace('/[^a-zäöüß]+/u', ' ', $p);
        $words = array_values(array_filter(explode(' ', $p), static fn (string $w) => mb_strlen($w) >= 3 && !\in_array($w, ['ihr', 'einkauf', 'bei', 'pp', 'payments', 'der', 'die', 'das', 'und'], true)));

        return implode(' ', \array_slice($words, 0, 3));
    }

    /**
     * @param list<array<string, mixed>> $items chronologisch
     *
     * @return array<string, mixed>|null
     */
    private static function analyse(string $key, array $items, \DateTimeImmutable $today): ?array
    {
        $gaps = [];
        for ($i = 1, $n = \count($items); $i < $n; ++$i) {
            $gaps[] = (new \DateTimeImmutable($items[$i - 1]['datum']))->diff(new \DateTimeImmutable($items[$i]['datum']))->days;
        }
        $median = self::median($gaps);

        $found = null;
        foreach (self::INTERVALS as $name => [$days, $tol]) {
            if (abs($median - $days) <= $tol) {
                $found = $name;
                break;
            }
        }
        if (null === $found) {
            return null;
        }
        [$days, $tol, $months] = self::INTERVALS[$found];
        // Mindestens 3 Buchungen (jährlich/halbjährlich: 2) und die meisten Abstände passen
        $minCount = \in_array($found, ['yearly', 'halfyearly'], true) ? 2 : 3;
        $fit = \count(array_filter($gaps, static fn (int $g) => abs($g - $days) <= $tol * 1.5));
        if (\count($items) < $minCount || $fit / \count($gaps) < 0.7) {
            return null;
        }

        $last = $items[\count($items) - 1];
        $lastDate = new \DateTimeImmutable($last['datum']);
        $next = $months > 0 ? self::addMonths($lastDate, $months) : $lastDate->modify('+7 days');
        // Serie gilt als beendet, wenn sie deutlich überfällig ist
        $overdue = (int) $next->diff($today)->format('%r%a');
        if ($overdue > max(10, $tol * 2)) {
            return null;
        }
        while ($next < $today) {
            $next = $months > 0 ? self::addMonths($next, $months) : $next->modify('+7 days');
        }

        $recent = array_map(static fn (array $t) => (float) $t['betrag'], \array_slice($items, -3));
        $amount = round(self::median($recent), 2);
        $spread = max($recent) - min($recent);
        $perMonth = 'weekly' === $found ? $amount * 52 / 12 : $amount / $months;
        $categories = array_values(array_filter(array_map(static fn (array $t) => $t['category_id'] ?? null, $items)));

        return [
            'key' => $key,
            'name' => trim((string) ($last['empfaenger_name'] ?? '')) ?: self::purposeSignature($last['zweck_full']),
            'purpose' => $last['zweck_full'],
            'interval' => $found,
            'interval_label' => self::LABELS[$found],
            'amount' => $amount,
            'variable' => abs($amount) > 0 && $spread / abs($amount) > 0.1,
            'monthly' => round($perMonth, 2),
            'count' => \count($items),
            'first' => $items[0]['datum'],
            'last' => $last['datum'],
            'next' => $next,
            'category_id' => [] !== $categories ? self::mode($categories) : null,
            'iban' => strtoupper((string) preg_replace('/\s+/', '', (string) ($last['empfaenger_konto'] ?? ''))),
            'ids' => array_map(static fn (array $t) => (int) $t['id'], $items),
        ];
    }

    public static function addMonths(\DateTimeImmutable $d, int $months): \DateTimeImmutable
    {
        $day = (int) $d->format('d');
        $first = $d->modify('first day of this month')->modify("+{$months} months");

        return $first->setDate((int) $first->format('Y'), (int) $first->format('m'), min($day, (int) $first->format('t')));
    }

    /** @param list<int|float> $values */
    private static function median(array $values): float
    {
        sort($values);
        $n = \count($values);

        return 0 === $n ? 0.0 : ($n % 2 ? (float) $values[intdiv($n, 2)] : ($values[$n / 2 - 1] + $values[$n / 2]) / 2);
    }

    /** @param list<int> $values */
    private static function mode(array $values): int
    {
        $counts = array_count_values($values);
        arsort($counts);

        return (int) array_key_first($counts);
    }
}
