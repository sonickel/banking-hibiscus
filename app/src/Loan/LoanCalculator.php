<?php

declare(strict_types=1);

namespace App\Loan;

/**
 * Annuitätendarlehen mit monatlicher Rate (Zinsen = Restschuld × Sollzins / 12, wie bei deutschen Banken üblich).
 * Reine Rechnung, ohne Datenbank.
 */
final class LoanCalculator
{
    private const MAX_MONTHS = 720;

    /**
     * Plan ab einer Restschuld: Monat für Monat Zins, Tilgung und Restschuld.
     *
     * @return array{rows: list<array{date: \DateTimeImmutable, interest: float, principal: float, balance: float}>,
     *               payoff: ?\DateTimeImmutable, interest_total: float, endless: bool}
     */
    public static function schedule(float $balance, float $ratePct, float $payment, \DateTimeImmutable $firstPayment, float $annualExtra = 0.0, int $extraMonth = 7, ?int $skipYear = null): array
    {
        $rows = [];
        $interestTotal = 0.0;
        $date = $firstPayment;
        $balance = round(max(0.0, $balance), 2);
        $endless = $annualExtra <= 0 && $payment <= round($balance * $ratePct / 1200, 2);
        for ($i = 0; $balance > 0.004 && $i < self::MAX_MONTHS && !$endless; ++$i) {
            $interest = round($balance * $ratePct / 1200, 2);
            $principal = min(round($payment - $interest, 2), $balance);
            $extra = 0.0;
            if ($annualExtra > 0 && (int) $date->format('n') === $extraMonth && (int) $date->format('Y') !== $skipYear) {
                $extra = min($annualExtra, $balance - $principal);
            }
            $balance = round($balance - $principal - $extra, 2);
            $interestTotal += $interest;
            $rows[] = ['date' => $date, 'interest' => $interest, 'principal' => $principal + $extra, 'balance' => $balance, 'extra' => $extra];
            $date = $date->modify('+1 month');
        }

        return [
            'rows' => $rows,
            'payoff' => !$endless && $balance <= 0.004 && [] !== $rows ? $rows[\count($rows) - 1]['date'] : null,
            'interest_total' => round($interestTotal, 2),
            'endless' => $endless || $balance > 0.004,
        ];
    }

    /** Restschuld nach $months regulären Raten ab Auszahlung (ohne Sondertilgungen). */
    public static function plannedBalance(float $principal, float $ratePct, float $payment, int $months): float
    {
        $balance = round($principal, 2);
        for ($i = 0; $i < $months && $balance > 0.004; ++$i) {
            $interest = round($balance * $ratePct / 1200, 2);
            $balance = round(max(0.0, $balance - ($payment - $interest)), 2);
        }

        return $balance;
    }

    /** Ganze Monate zwischen zwei Daten (Tag wird berücksichtigt). */
    public static function monthsBetween(\DateTimeImmutable $from, \DateTimeImmutable $to): int
    {
        if ($to <= $from) {
            return 0;
        }
        $d = $from->diff($to);

        return $d->y * 12 + $d->m;
    }

    /**
     * Restschuld zu einem Stichtag laut Plan.
     *
     * @param array{rows: list<array{date: \DateTimeImmutable, balance: float}>} $schedule
     */
    public static function balanceAt(array $schedule, \DateTimeImmutable $date, float $start): float
    {
        $balance = $start;
        foreach ($schedule['rows'] as $row) {
            if ($row['date'] > $date) {
                break;
            }
            $balance = $row['balance'];
        }

        return $balance;
    }

    /**
     * Jahresübersicht aus dem Monatsplan.
     *
     * @param array{rows: list<array{date: \DateTimeImmutable, interest: float, principal: float, balance: float}>} $schedule
     *
     * @return list<array{year: int, interest: float, principal: float, balance: float}>
     */
    public static function byYear(array $schedule): array
    {
        $years = [];
        foreach ($schedule['rows'] as $row) {
            $y = (int) $row['date']->format('Y');
            $years[$y] ??= ['year' => $y, 'interest' => 0.0, 'principal' => 0.0, 'balance' => 0.0];
            $years[$y]['interest'] = round($years[$y]['interest'] + $row['interest'], 2);
            $years[$y]['principal'] = round($years[$y]['principal'] + $row['principal'], 2);
            $years[$y]['balance'] = $row['balance'];
        }

        return array_values($years);
    }
}
