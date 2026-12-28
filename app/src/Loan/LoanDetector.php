<?php

declare(strict_types=1);

namespace App\Loan;

/**
 * Erkennt Eckdaten eines Darlehens aus den Buchungen des Darlehenskontos:
 * Auszahlungen (Belastungen ab 1.000 €, auch in Teilbeträgen), Bereitstellungszinsen
 * (kleinere Belastungen vor der letzten Auszahlung) und die monatliche Rate (häufigster Gutschriftbetrag).
 */
final class LoanDetector
{
    private const PAYOUT_MIN = 1000.0;

    /**
     * @param list<array{datum: string, betrag: float, zweck: string}> $bookings
     *
     * @return array{payouts: list<array{datum: string, betrag: float}>, principal: ?float, start_date: ?string,
     *               commitment_interest: float, commitment_count: int, monthly_rate: ?float, rate_since: ?string}
     */
    public static function detect(array $bookings): array
    {
        $payouts = [];
        foreach ($bookings as $b) {
            if ($b['betrag'] <= -self::PAYOUT_MIN) {
                $payouts[] = ['datum' => $b['datum'], 'betrag' => round(-$b['betrag'], 2)];
            }
        }
        $lastPayout = [] === $payouts ? null : $payouts[\count($payouts) - 1]['datum'];

        $commitment = 0.0;
        $commitmentCount = 0;
        foreach ($bookings as $b) {
            if ($b['betrag'] < 0 && $b['betrag'] > -self::PAYOUT_MIN
                && (null === $lastPayout ? false !== stripos($b['zweck'], 'bereitstell') : $b['datum'] <= $lastPayout)) {
                $commitment += -$b['betrag'];
                ++$commitmentCount;
            }
        }

        // Rate: häufigster Gutschriftbetrag (mind. 3-mal), bei Gleichstand der zuletzt gezahlte
        $counts = [];
        $first = [];
        $last = [];
        foreach ($bookings as $b) {
            if ($b['betrag'] > 0) {
                $k = number_format($b['betrag'], 2, '.', '');
                $counts[$k] = ($counts[$k] ?? 0) + 1;
                $first[$k] ??= $b['datum'];
                $last[$k] = $b['datum'];
            }
        }
        $rate = null;
        foreach ($counts as $k => $n) {
            if ($n >= 3 && (null === $rate || $n > $counts[$rate] || ($n === $counts[$rate] && $last[$k] > $last[$rate]))) {
                $rate = (string) $k;
            }
        }

        return [
            'payouts' => $payouts,
            'principal' => [] === $payouts ? null : round(array_sum(array_column($payouts, 'betrag')), 2),
            'start_date' => $payouts[0]['datum'] ?? null,
            'commitment_interest' => round($commitment, 2),
            'commitment_count' => $commitmentCount,
            'monthly_rate' => null === $rate ? null : (float) $rate,
            'rate_since' => null === $rate ? null : $first[$rate],
        ];
    }
}
