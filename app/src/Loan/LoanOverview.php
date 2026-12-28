<?php

declare(strict_types=1);

namespace App\Loan;

use App\Hibiscus\HibiscusReader;

/**
 * Kennzahlen je Kredit: Restschuld (vom Bankkonto, sonst laut Plan), Tilgungsfortschritt,
 * Sondertilgungen aus den Buchungen, Restschuld am Ende der Zinsbindung, Enddatum und Jahresplan.
 */
final class LoanOverview
{
    public function __construct(
        private readonly LoanRepository $loans,
        private readonly HibiscusReader $hibiscus,
    ) {
    }

    /** @return array{loans: list<array<string, mixed>>, unlinked: list<array<string, mixed>>, total_balance: float, total_rate: float} */
    public function build(?\DateTimeImmutable $today = null): array
    {
        $today ??= new \DateTimeImmutable('today');
        $accounts = [];
        foreach ($this->hibiscus->isAvailable() ? $this->hibiscus->accounts() : [] as $a) {
            $accounts[(int) $a['id']] = $a;
        }

        $out = [];
        $linked = [];
        foreach ($this->loans->all() as $loan) {
            $kontoId = null === $loan['konto_id'] ? null : (int) $loan['konto_id'];
            $linked[$kontoId ?? 0] = true;
            $out[] = $this->one($loan, null !== $kontoId ? ($accounts[$kontoId] ?? null) : null, $today);
        }

        // Darlehenskonten aus Hibiscus (FinTS-Kontoart 40–49) ohne Basisdaten
        $unlinked = array_values(array_filter($accounts, static fn (array $a) => (int) ($a['acctype'] ?? 0) >= 40 && (int) $a['acctype'] < 50 && !isset($linked[(int) $a['id']])));

        return [
            'loans' => $out,
            'unlinked' => $unlinked,
            'total_balance' => round(array_sum(array_column($out, 'balance')), 2),
            'total_rate' => round(array_sum(array_map(static fn (array $l) => $l['balance'] > 0 ? (float) $l['loan']['monthly_rate'] : 0.0, $out)), 2),
        ];
    }

    /**
     * @param array<string, mixed>      $loan
     * @param array<string, mixed>|null $konto
     *
     * @return array<string, mixed>
     */
    private function one(array $loan, ?array $konto, \DateTimeImmutable $today): array
    {
        $principal = (float) $loan['principal'];
        $rate = (float) $loan['interest_rate'];
        $payment = (float) $loan['monthly_rate'];
        $start = new \DateTimeImmutable((string) $loan['start_date']);
        $fixedUntil = $loan['fixed_until'] ? new \DateTimeImmutable((string) $loan['fixed_until']) : null;

        $elapsed = LoanCalculator::monthsBetween($start, $today);
        $planned = LoanCalculator::plannedBalance($principal, $rate, $payment, $elapsed);
        $fromBank = null !== $konto && null !== $konto['saldo'];
        $balance = $fromBank ? round(abs(min(0.0, (float) $konto['saldo'])), 2) : $planned;

        // Buchungen auf dem Darlehenskonto: Raten und Sondertilgungen
        $credits = null !== $konto ? $this->hibiscus->creditsOnAccount((int) $konto['id']) : [];
        $extras = array_values(array_filter($credits, static fn (array $c) => $c['betrag'] > $payment * 1.2 + 1));
        $yearAgo = $today->modify('-12 months')->format('Y-m-d');
        $paid12 = round(array_sum(array_map(static fn (array $c) => $c['datum'] > $yearAgo ? $c['betrag'] : 0.0, $credits)), 2);

        // nächste Rate: gleicher Tag wie die Auszahlung, im nächsten Monat
        $day = min(28, (int) $start->format('d'));
        $next = $today->setDate((int) $today->format('Y'), (int) $today->format('m'), $day);
        if ($next <= $today) {
            $next = $next->modify('+1 month');
        }
        if ($next <= $start) {
            $next = $start->modify('+1 month');
        }

        $plannedExtra = (float) ($loan['planned_extra'] ?? 0);
        $extraMonth = (int) ($loan['planned_extra_month'] ?? 7);
        $thisYear = (int) $today->format('Y');
        $doneThisYear = [] !== array_filter($extras, static fn (array $e) => (int) substr($e['datum'], 0, 4) === $thisYear);
        $withoutExtra = LoanCalculator::schedule($balance, $rate, $payment, $next);
        $projection = $plannedExtra > 0
            ? LoanCalculator::schedule($balance, $rate, $payment, $next, $plannedExtra, $extraMonth, $doneThisYear ? $thisYear : null)
            : $withoutExtra;
        $years = self::fullPlan($principal, $rate, $payment, $start, $extras, $projection, $today, $fixedUntil);

        $saved = null;
        if ($fromBank && $planned - $balance > 1) {
            $plan = LoanCalculator::schedule($planned, $rate, $payment, $next);
            if (!$plan['endless'] && !$projection['endless']) {
                $saved = [
                    'months' => \count($plan['rows']) - \count($projection['rows']),
                    'interest' => round($plan['interest_total'] - $projection['interest_total'], 2),
                    'amount' => round($planned - $balance, 2),
                ];
            }
        }

        return [
            'loan' => $loan,
            'konto' => $konto,
            'balance' => $balance,
            'from_bank' => $fromBank,
            'planned_today' => $planned,
            'paid_pct' => $principal > 0 ? max(0.0, min(100.0, round(($principal - $balance) / $principal * 100, 1))) : 0.0,
            'next_payment' => $next,
            'interest_next_12' => round(array_sum(array_column(\array_slice($projection['rows'], 0, 12), 'interest')), 2),
            'principal_next_12' => round(array_sum(array_column(\array_slice($projection['rows'], 0, 12), 'principal')), 2),
            'payoff' => $projection['payoff'],
            'endless' => $projection['endless'],
            'remaining_interest' => $projection['interest_total'],
            'fixed_until' => $fixedUntil,
            'balance_at_fixed' => null !== $fixedUntil && $fixedUntil > $today ? LoanCalculator::balanceAt($projection, $fixedUntil, $balance) : null,
            'extras' => $extras,
            'paid_12m' => $paid12,
            'has_bookings' => [] !== $credits,
            'saved' => $saved,
            'planned_extra' => $plannedExtra > 0 ? [
                'amount' => $plannedExtra,
                'month' => $extraMonth,
                'skip_this_year' => $doneThisYear,
                'payoff_without' => $withoutExtra['payoff'],
                'endless_without' => $withoutExtra['endless'],
                'interest_saved' => round($withoutExtra['interest_total'] - $projection['interest_total'], 2),
                'balance_at_fixed_without' => null !== $fixedUntil && $fixedUntil > $today ? LoanCalculator::balanceAt($withoutExtra, $fixedUntil, $balance) : null,
            ] : null,
            'years' => $years,
            'chart' => self::chart($balance, array_values(array_filter($years, static fn (array $y) => 'past' !== $y['state'])), $today, $fixedUntil, $projection['payoff']),
        ];
    }

    /**
     * Tilgungsplan ab Beginn: vergangene Monate nachgerechnet (mit Sondertilgungen aus den Buchungen),
     * ab der nächsten Rate die Prognose ab der echten Restschuld. Das laufende Jahr zeigt, was noch kommt.
     *
     * @param list<array{datum: string, betrag: float}> $extras
     *
     * @return list<array{year: int, interest: float, principal: float, balance: float, state: string, open_interest: float, open_principal: float, open_count: int}>
     */
    private static function fullPlan(float $principal, float $rate, float $payment, \DateTimeImmutable $start, array $extras, array $projection, \DateTimeImmutable $today, ?\DateTimeImmutable $fixedUntil = null): array
    {
        $rows = [];
        $bal = round($principal, 2);
        $date = $start->modify('+1 month');
        for ($i = 0; $date <= $today && $bal > 0.004 && $i < 1200; ++$i) {
            $interest = round($bal * $rate / 1200, 2);
            $tilg = min(round($payment - $interest, 2), $bal);
            foreach ($extras as $e) {
                if (substr($e['datum'], 0, 7) === $date->format('Y-m')) {
                    $tilg = min($bal, $tilg + $e['betrag']);
                }
            }
            $bal = round($bal - $tilg, 2);
            $rows[] = ['date' => $date, 'interest' => $interest, 'principal' => $tilg, 'balance' => $bal, 'future' => false];
            $date = $date->modify('+1 month');
        }
        foreach ($projection['rows'] as $r) {
            // Plan endet mit der Zinsbindung: danach gilt ein neuer Vertrag (Anschlussfinanzierung)
            if (null !== $fixedUntil && $r['date'] > $fixedUntil) {
                break;
            }
            $rows[] = $r + ['future' => true];
        }
        $thisYear = (int) $today->format('Y');
        $years = [];
        foreach ($rows as $r) {
            $y = (int) $r['date']->format('Y');
            $years[$y] ??= ['year' => $y, 'interest' => 0.0, 'principal' => 0.0, 'balance' => 0.0,
                'state' => $y < $thisYear ? 'past' : ($y === $thisYear ? 'current' : 'future'),
                'open_interest' => 0.0, 'open_principal' => 0.0, 'open_count' => 0, 'end' => false];
            $years[$y]['interest'] = round($years[$y]['interest'] + $r['interest'], 2);
            $years[$y]['principal'] = round($years[$y]['principal'] + $r['principal'], 2);
            $years[$y]['balance'] = $r['balance'];
            if ($r['future'] && $y === $thisYear) {
                $years[$y]['open_interest'] = round($years[$y]['open_interest'] + $r['interest'], 2);
                $years[$y]['open_principal'] = round($years[$y]['open_principal'] + $r['principal'], 2);
                ++$years[$y]['open_count'];
            }
        }

        $years = array_values($years);
        if (null !== $fixedUntil && [] !== $years && $years[\count($years) - 1]['balance'] > 0.004) {
            $years[\count($years) - 1]['end'] = true;
        }

        return $years;
    }

    /**
     * Punkte für ein kleines SVG-Diagramm der Restschuld (Jahresende).
     *
     * @param list<array{year: int, balance: float}> $years
     *
     * @return array{points: string, area: string, fixed_x: ?float, labels: list<array{x: float, text: string}>, w: int, h: int}|null
     */
    private static function chart(float $balance, array $years, \DateTimeImmutable $today, ?\DateTimeImmutable $fixedUntil, ?\DateTimeImmutable $payoff): ?array
    {
        if ($balance <= 0 || [] === $years) {
            return null;
        }
        [$w, $h, $pad] = [1000, 150, 6];
        $frac = static fn (\DateTimeImmutable $d) => (float) $d->format('Y') + ((int) $d->format('z')) / 365;
        $start = (float) $today->format('Y') + ((int) $today->format('z')) / 365;
        $pts = [[$start, $balance]];
        foreach ($years as $y) {
            // letzter Punkt: genau zum Tilgungsende statt Jahresende
            $pts[] = [$y['balance'] <= 0 && null !== $payoff ? max($start, $frac($payoff)) : $y['year'] + 1.0, $y['balance']];
        }
        $end = $pts[\count($pts) - 1][0];
        $span = max(0.5, $end - $start);
        $x = static fn (float $t) => round($pad + ($t - $start) / $span * ($w - 2 * $pad), 1);
        $yy = static fn (float $b) => round($pad + (1 - $b / $balance) * ($h - 2 * $pad), 1);
        $line = implode(' ', array_map(static fn (array $p) => $x($p[0]).','.$yy($p[1]), $pts));
        $labels = [];
        $step = max(1, (int) ceil(\count($years) / 6));
        foreach ($years as $i => $y) {
            if (0 === $i % $step && $y['year'] + 0.5 >= $start && $y['year'] + 0.5 <= $end) {
                $labels[] = ['x' => $x($y['year'] + 0.5), 'text' => (string) $y['year']];
            }
        }
        $fixedX = null;
        if (null !== $fixedUntil && $fixedUntil > $today) {
            $t = (float) $fixedUntil->format('Y') + ((int) $fixedUntil->format('z')) / 365;
            $fixedX = $t <= $end ? $x($t) : null;
        }

        return [
            'points' => $line,
            'area' => $x($start).','.($h - $pad).' '.$line.' '.$x($end).','.($h - $pad),
            'fixed_x' => $fixedX,
            'labels' => $labels,
            'w' => $w,
            'h' => $h,
        ];
    }
}
