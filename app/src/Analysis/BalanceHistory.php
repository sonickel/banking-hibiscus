<?php

declare(strict_types=1);

namespace App\Analysis;

use App\Hibiscus\HibiscusReader;
use App\Loan\LoanRepository;

/** Verlauf des Kontostands: ein Konto oder die Summe aller Konten ohne Kredite und Bausparen. */
final class BalanceHistory
{
    public function __construct(private readonly HibiscusReader $hibiscus, private readonly LoanRepository $loans)
    {
    }

    /**
     * @param list<array<string, mixed>> $accounts siehe HibiscusReader::accounts()
     *
     * @return array{chart: ?BalanceChart, total: bool, names: list<string>, late: list<array{name: string, from: \DateTimeImmutable}>}
     *         late: Konten, deren Buchungen erst später als die der anderen beginnen
     */
    public function forAccounts(array $accounts, ?int $accountId, \DateTimeImmutable $today): array
    {
        $loanIds = null === $accountId ? array_map(static fn (array $l) => (int) $l['konto_id'], $this->loans->all()) : [];
        $used = [];
        foreach ($accounts as $a) {
            $id = (int) $a['id'];
            $type = (int) ($a['acctype'] ?? 0);
            $isLoan = ($type >= 40 && $type < 50) || ($type >= 70 && $type < 80) || \in_array($id, $loanIds, true);
            $wanted = null === $accountId ? !$isLoan && \in_array($a['waehrung'] ?? 'EUR', ['EUR', ''], true) : $id === $accountId;
            // Ohne Abruf kennt Hibiscus keinen Saldo
            if ($wanted && null !== $a['saldo'] && null !== $a['saldo_datum']) {
                $used[$id] = $a;
            }
        }
        $changes = $this->hibiscus->dailyChanges(array_keys($used));
        $none = ['chart' => null, 'total' => null === $accountId, 'names' => [], 'late' => []];
        if ([] === $changes) {
            return $none;
        }

        $sum = [];
        foreach ($changes as $days) {
            foreach ($days as $day => $amount) {
                $sum[$day] = ($sum[$day] ?? 0.0) + $amount;
            }
        }
        $chart = new BalanceChart(array_sum(array_map(static fn (array $a) => (float) $a['saldo'], $used)), $sum, $today);
        $late = [];
        foreach ($changes as $id => $days) {
            $from = new \DateTimeImmutable((string) array_key_first($days));
            // Ein paar Wochen Abstand sind nur der Abstand zwischen zwei Buchungen
            if ($from > $chart->firstDay()->modify('+31 days')) {
                $late[] = ['name' => self::name($used[$id]), 'from' => $from];
            }
        }

        return ['chart' => $chart, 'names' => array_values(array_map(self::name(...), $used)), 'late' => $late] + $none;
    }

    private static function name(array $account): string
    {
        return (string) ($account['bezeichnung'] ?: $account['name']);
    }
}
