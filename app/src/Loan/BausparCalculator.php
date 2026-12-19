<?php

declare(strict_types=1);

namespace App\Loan;

/**
 * Bausparvertrag: Guthaben = eingetragener Stand + Sparraten seit dem Stichtag (Abbuchungen von den eigenen Konten)
 * − Jahresentgelt je Jahreswechsel. Rate = häufigster Abbuchungsbetrag. Zinsen sind vernachlässigbar und fehlen.
 */
final class BausparCalculator
{
    /**
     * @param array<string, mixed>                                $contract
     * @param list<array{datum: string, betrag: float}>          $debits   Abbuchungen (betrag negativ), passend zum Suchtext, ab Stichtag
     *
     * @return array<string, mixed>
     */
    public static function evaluate(array $contract, array $debits, \DateTimeImmutable $today): array
    {
        $sum = (float) $contract['target_sum'];
        $since = (string) $contract['balance_date'];
        $fee = (float) ($contract['annual_fee'] ?? 0);
        $minPct = (float) $contract['min_pct'];

        $paid = 0.0;
        $counts = [];
        $last = null;
        foreach ($debits as $d) {
            $a = round(-$d['betrag'], 2);
            if ($a <= 0) {
                continue;
            }
            // Rate auch aus Buchungen vor dem Stichtag erkennen, eingerechnet wird nur danach
            $k = number_format($a, 2, '.', '');
            $counts[$k] = ($counts[$k] ?? 0) + 1;
            $last = $d['datum'];
            if ($d['datum'] > $since) {
                $paid += $a;
            }
        }
        arsort($counts);
        $rate = [] === $counts ? null : (float) array_key_first($counts);

        $fees = 0.0;
        for ($y = (int) substr($since, 0, 4) + 1; $y <= (int) $today->format('Y'); ++$y) {
            $fees += $fee;
        }
        $balance = round((float) $contract['balance'] + $paid - $fees, 2);

        $reach = static function (float $target) use ($balance, $rate, $fee, $today): ?\DateTimeImmutable {
            if ($balance >= $target) {
                return $today;
            }
            if (null === $rate || $rate * 12 <= $fee) {
                return null;
            }
            $b = $balance;
            $d = $today;
            for ($i = 0; $i < 600 && $b < $target; ++$i) {
                $d = $d->modify('first day of next month');
                if ('01' === $d->format('m')) {
                    $b -= $fee;
                }
                $b += $rate;
            }

            return $b >= $target ? $d : null;
        };

        return [
            'contract' => $contract,
            'balance' => $balance,
            'paid_since' => round($paid, 2),
            'last_payment' => $last,
            'rate' => $rate,
            'pct' => $sum > 0 ? round($balance / $sum * 100, 1) : 0.0,
            'min_amount' => round($sum * $minPct / 100, 2),
            'min_date' => $reach($sum * $minPct / 100),
            'full_date' => $reach($sum),
            'loan_amount' => round(max(0.0, $sum - $balance), 2),
        ];
    }
}
