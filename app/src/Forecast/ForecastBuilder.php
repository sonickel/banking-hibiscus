<?php

declare(strict_types=1);

namespace App\Forecast;

use App\Category\Categorizer;
use App\Category\CategoryRepository;
use App\Category\DefaultCategories;
use App\Category\RuleMatcher;
use App\Hibiscus\HibiscusReader;
use App\Loan\LoanOverview;
use App\Pot\PotLedger;

/**
 * Prognose für die nächsten 12 Monate: erkannte wiederkehrende Zahlungen (ohne ignorierte),
 * geplante Einträge und ein Durchschnitt der übrigen Ausgaben. Kreditraten enden mit dem Kredit.
 */
final class ForecastBuilder
{
    public const MONTHS = 12;
    private const HISTORY_MONTHS = 26; // jährliche Zahlungen brauchen zwei Jahre
    private const OTHER_MONTHS = 6;

    public function __construct(
        private readonly HibiscusReader $hibiscus,
        private readonly CategoryRepository $categories,
        private readonly Categorizer $categorizer,
        private readonly ForecastRepository $repo,
        private readonly LoanOverview $loans,
        private readonly PotLedger $pots,
    ) {
    }

    public function isAvailable(): bool
    {
        return $this->hibiscus->isAvailable();
    }

    /** @return array<string, mixed> */
    public function build(?\DateTimeImmutable $today = null): array
    {
        $today ??= new \DateTimeImmutable('today');
        $this->categorizer->run();
        $assign = $this->categories->allAssignments();
        $allCats = $this->categories->all();
        $own = $this->hibiscus->ownIbans();
        $ownTransfer = array_flip(array_map([RuleMatcher::class, 'normalizeIban'], $own['transfer']));
        $ownLoan = array_flip(array_map([RuleMatcher::class, 'normalizeIban'], $own['loan']));

        // Umbuchungen zwischen eigenen Konten zählen nicht, ebenso Geld anderer Personen (Töpfe)
        $foreign = $this->pots->foreignByTransaction();
        $tx = [];
        foreach ($this->hibiscus->transactionsSince($today->modify('first day of this month')->modify('-'.self::HISTORY_MONTHS.' months')) as $t) {
            $cat = $assign[$t['id']]['category_id'] ?? null;
            if (DefaultCategories::TRANSFER === $cat || isset($ownTransfer[RuleMatcher::normalizeIban((string) $t['empfaenger_konto'])])) {
                continue;
            }
            $t['betrag'] = round($t['betrag'] - ($foreign[$t['id']] ?? 0.0), 2);
            if (abs($t['betrag']) < 0.005) {
                continue;
            }
            $t['category_id'] = $cat;
            $tx[] = $t;
        }

        $states = $this->repo->states();
        $loanEnds = $this->loanEnds();
        $series = RecurringDetector::detect($tx, $today);
        foreach ($series as &$s) {
            $s['status'] = $states[$s['key']] ?? 'new';
            $cat = null !== $s['category_id'] ? ($allCats[$s['category_id']] ?? null) : null;
            $s['category'] = $cat;
            $group = $cat ? ($cat['parent_id'] ?? $cat['id']) : null;
            $s['is_abo'] = $s['amount'] < 0 && (800 === $group
                || (null === $cat && !$s['variable'] && abs($s['amount']) <= 60 && \in_array($s['interval'], ['monthly', 'yearly'], true)));
            $s['ends'] = $loanEnds[$s['iban']] ?? null;
        }
        unset($s);
        $active = array_values(array_filter($series, static fn (array $s) => 'ignored' !== $s['status']));

        // Durchschnitt der übrigen Ausgaben der letzten 6 vollen Monate
        $inSeries = [];
        foreach ($series as $s) {
            foreach ($s['ids'] as $id) {
                $inSeries[$id] = true;
            }
        }
        $from = $today->modify('first day of this month')->modify('-'.self::OTHER_MONTHS.' months')->format('Y-m-d');
        $to = $today->modify('first day of this month')->format('Y-m-d');
        // Einmalige Zahlungen auf die eigenen Darlehen (Sondertilgungen) wiederholen sich nicht und zählen nicht in den Durchschnitt
        $other = 0.0;
        $oneOff = 0.0;
        foreach ($tx as $t) {
            if ($t['betrag'] < 0 && !isset($inSeries[$t['id']]) && $t['datum'] >= $from && $t['datum'] < $to) {
                if (1102 === $t['category_id'] || isset($ownLoan[RuleMatcher::normalizeIban((string) $t['empfaenger_konto'])])) {
                    $oneOff += $t['betrag'];
                    continue;
                }
                $other += $t['betrag'];
            }
        }
        $otherMonthly = round($other / self::OTHER_MONTHS, 2);

        $planned = $this->repo->planned();
        $money = PotLedger::summary($this->currentBalance(), $this->pots->pots());
        $balance = $money['own'];
        $months = [];
        $monthStart = $today->modify('first day of this month');
        for ($m = 0; $m < self::MONTHS; ++$m) {
            $start = $monthStart->modify("+{$m} months");
            $end = $start->modify('last day of this month');
            $row = ['month' => $start, 'income' => 0.0, 'fixed' => 0.0, 'other' => 0.0, 'items' => []];
            foreach ($active as $s) {
                foreach (self::occurrences($s['next'], $s['interval'], $start, $end, $today, $s['ends']) as $d) {
                    $s['amount'] > 0 ? $row['income'] += $s['amount'] : $row['fixed'] += $s['amount'];
                    $row['items'][] = ['date' => $d, 'name' => $s['name'], 'amount' => $s['amount'], 'planned' => false];
                }
            }
            foreach ($planned as $p) {
                $end2 = $p['end_date'] ? new \DateTimeImmutable((string) $p['end_date']) : null;
                foreach (self::occurrences(new \DateTimeImmutable((string) $p['next_date']), (string) $p['repeat_every'], $start, $end, $today, $end2) as $d) {
                    $amount = (float) $p['amount'];
                    $amount > 0 ? $row['income'] += $amount : $row['fixed'] += $amount;
                    $row['items'][] = ['date' => $d, 'name' => (string) $p['name'], 'amount' => $amount, 'planned' => true];
                }
            }
            // laufender Monat: nur der Rest des Monats
            $share = 0 === $m ? max(0.0, ((int) $end->format('d') - (int) $today->format('d')) / (int) $end->format('t')) : 1.0;
            $row['other'] = round($otherMonthly * $share, 2);
            $row['income'] = round($row['income'], 2);
            $row['fixed'] = round($row['fixed'], 2);
            $row['net'] = round($row['income'] + $row['fixed'] + $row['other'], 2);
            $balance = round($balance + $row['net'], 2);
            $row['balance'] = $balance;
            usort($row['items'], static fn (array $a, array $b) => $a['date'] <=> $b['date']);
            $months[] = $row;
        }

        $fixedMonthly = round(array_sum(array_map(static fn (array $s) => $s['amount'] < 0 ? $s['monthly'] : 0.0, $active)), 2);
        $incomeMonthly = round(array_sum(array_map(static fn (array $s) => $s['amount'] > 0 ? $s['monthly'] : 0.0, $active)), 2);
        $abos = array_values(array_filter($active, static fn (array $s) => $s['is_abo']));

        return [
            'today' => $today,
            'start_balance' => $money['own'],
            'foreign_balance' => $money['foreign'],
            'months' => $months,
            'series' => $series,
            'planned' => $planned,
            'other_monthly' => $otherMonthly,
            'one_off_loan' => round($oneOff, 2),
            'fixed_monthly' => $fixedMonthly,
            'income_monthly' => $incomeMonthly,
            'abos' => $abos,
            'abo_monthly' => round(array_sum(array_column($abos, 'monthly')), 2),
            'totals' => [
                'income' => round(array_sum(array_column($months, 'income')), 2),
                'expense' => round(array_sum(array_column($months, 'fixed')) + array_sum(array_column($months, 'other')), 2),
                'net' => round(array_sum(array_column($months, 'net')), 2),
                'end_balance' => [] !== $months ? $months[\count($months) - 1]['balance'] : $money['own'],
            ],
            'chart' => self::chart($months),
        ];
    }

    /** @return list<\DateTimeImmutable> Termine einer Serie im Monat, ab heute, bis zum Ende */
    public static function occurrences(\DateTimeImmutable $next, string $interval, \DateTimeImmutable $start, \DateTimeImmutable $end, \DateTimeImmutable $today, ?\DateTimeImmutable $until): array
    {
        $months = match ($interval) {
            'monthly' => 1, 'quarterly' => 3, 'halfyearly' => 6, 'yearly' => 12, 'weekly' => 0, default => -1,
        };
        $out = [];
        $d = $next;
        for ($i = 0; $i < 600 && $d <= $end; ++$i) {
            if ($d >= $start && $d >= $today && (null === $until || $d <= $until)) {
                $out[] = $d;
            }
            if ($months < 0) {
                break; // einmalig
            }
            $d = 0 === $months ? $d->modify('+7 days') : RecurringDetector::addMonths($next, $months * ($i + 1));
        }

        return $out;
    }

    /** Summe der normalen Konten (ohne Darlehen), wie in der Übersicht. */
    private function currentBalance(): float
    {
        $sum = 0.0;
        foreach ($this->hibiscus->accounts() as $a) {
            $type = (int) ($a['acctype'] ?? 0);
            if (($type >= 40 && $type < 50) || ($type >= 70 && $type < 80) || 'EUR' !== ($a['waehrung'] ?? 'EUR')) {
                continue;
            }
            $sum += (float) $a['saldo'];
        }

        return round($sum, 2);
    }

    /** @return array<string, \DateTimeImmutable> IBAN des Darlehenskontos => letzte Rate */
    private function loanEnds(): array
    {
        $out = [];
        foreach ($this->loans->build()['loans'] as $l) {
            if (null !== $l['konto'] && $l['konto']['iban'] && $l['payoff']) {
                $out[RuleMatcher::normalizeIban((string) $l['konto']['iban'])] = $l['payoff'];
            }
        }

        return $out;
    }

    /**
     * Balken (Ein-/Ausgänge) und Linie (Kontostand) als SVG-Koordinaten.
     *
     * @param list<array<string, mixed>> $months
     *
     * @return array<string, mixed>
     */
    private static function chart(array $months): array
    {
        [$w, $h, $pad] = [1000, 220, 10];
        $mid = $h / 2;
        $maxFlow = max(1.0, ...array_map(static fn (array $m) => max($m['income'], abs($m['fixed'] + $m['other'])), $months));
        $balances = array_column($months, 'balance');
        [$bMin, $bMax] = [min(0.0, ...$balances), max(1.0, ...$balances)];
        $slot = ($w - 2 * $pad) / \count($months);
        $bars = [];
        $line = [];
        foreach ($months as $i => $m) {
            $x = $pad + $i * $slot;
            $inH = $m['income'] / $maxFlow * ($mid - $pad);
            $outH = abs($m['fixed'] + $m['other']) / $maxFlow * ($mid - $pad);
            $bars[] = [
                'x' => round($x + $slot * 0.2, 1), 'w' => round($slot * 0.6, 1),
                'in_y' => round($mid - $inH, 1), 'in_h' => round($inH, 1),
                'out_y' => $mid, 'out_h' => round($outH, 1),
                'label' => self::monthLabel($m['month']), 'cx' => round($x + $slot / 2, 1),
            ];
            $line[] = round($x + $slot / 2, 1).','.round($pad + (1 - ($m['balance'] - $bMin) / ($bMax - $bMin)) * ($h - 2 * $pad), 1);
        }

        return ['w' => $w, 'h' => $h, 'mid' => $mid, 'bars' => $bars, 'line' => implode(' ', $line)];
    }

    public static function monthLabel(\DateTimeImmutable $d): string
    {
        return ['Jan', 'Feb', 'Mär', 'Apr', 'Mai', 'Jun', 'Jul', 'Aug', 'Sep', 'Okt', 'Nov', 'Dez'][(int) $d->format('n') - 1].' '.$d->format('y');
    }
}
