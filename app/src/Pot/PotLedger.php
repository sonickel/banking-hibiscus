<?php

declare(strict_types=1);

namespace App\Pot;

use App\Category\TxParts;
use App\Hibiscus\HibiscusReader;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Rechnet die Stände der Töpfe aus: zugeordnete Buchungen (ganz oder teilweise) plus Einträge von Hand.
 * Nichts davon wird gespeichert, der Stand passt also immer zu den Bankdaten.
 */
final class PotLedger implements ResetInterface
{
    /** So weit dürfen Eintrag und Bankbuchung für einen Verknüpfungsvorschlag auseinanderliegen. */
    private const LINK_DAYS = 45;

    /** @var array{rows: array<int, list<array<string, mixed>>>, foreign: array<int, float>, flows: list<array{string, float}>, missing: array<int, int>}|null */
    private ?array $data = null;

    public function __construct(
        private readonly HibiscusReader $hibiscus,
        private readonly PotRepository $pots,
        private readonly PotRuleRunner $rules,
    ) {
    }

    public function reset(): void
    {
        $this->data = null;
    }

    /** @return array<int, array<string, mixed>> Töpfe mit Stand ("balance") */
    public function pots(): array
    {
        $rows = $this->data()['rows'];

        return array_map(static fn (array $p) => $p + ['balance' => self::sum($rows[$p['id']] ?? []), 'count' => \count($rows[$p['id']] ?? [])], $this->pots->all());
    }

    /**
     * Was von einer Kontensumme mir gehört. Ein Topf im Minus ist ausgelegtes Geld: Es fehlt schon auf dem Konto
     * und zählt erst wieder mit, wenn es zurückkommt.
     *
     * @param array<int, array<string, mixed>> $pots aus pots()
     *
     * @return array{total: float, foreign: float, own: float, reserved: float, free: float, owed: float, has_foreign: bool}
     */
    public static function summary(float $total, array $pots): array
    {
        $foreign = $reserved = $owed = 0.0;
        $has = false;
        foreach ($pots as $p) {
            if ($p['is_foreign']) {
                $has = $has || !$p['archived'] || abs($p['balance']) >= 0.005;
                $p['balance'] > 0 ? $foreign += $p['balance'] : $owed -= $p['balance'];
            } else {
                $reserved += max(0.0, $p['balance']);
            }
        }
        $own = round($total - $foreign, 2);

        return ['total' => round($total, 2), 'foreign' => round($foreign, 2), 'own' => $own, 'reserved' => round($reserved, 2),
            'free' => round($own - $reserved, 2), 'owed' => round($owed, 2), 'has_foreign' => $has];
    }

    /** @return array<int, float> Umsatz-ID => Anteil mit Vorzeichen, der anderen gehört */
    public function foreignByTransaction(): array
    {
        return $this->data()['foreign'];
    }

    /** @return array{income: float, expense: float} Buchungen anderer im Zeitraum */
    public function foreignFlows(\DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $out = ['income' => 0.0, 'expense' => 0.0];
        foreach ($this->data()['flows'] as [$date, $amount]) {
            if ($date >= $from->format('Y-m-d') && $date <= $to->format('Y-m-d')) {
                $out[$amount > 0 ? 'income' : 'expense'] += $amount;
            }
        }

        return $out;
    }

    /** @return list<array<string, mixed>> Zeilen eines Topfs, älteste zuerst, mit laufendem Stand */
    public function rows(int $potId): array
    {
        $rows = $this->data()['rows'][$potId] ?? [];
        $sum = 0;
        foreach ($rows as &$r) {
            $sum += (int) round($r['amount'] * 100);
            $r['balance'] = $sum / 100;
        }
        unset($r);

        return $rows;
    }

    /** Zugeordnete Buchungen, die es in den Bankdaten nicht mehr gibt. */
    public function missing(int $potId): int
    {
        return $this->data()['missing'][$potId] ?? 0;
    }

    /** @return array<int, array<string, mixed>> Eintrag-ID => passende Bankbuchung (gleicher Betrag, nahes Datum) */
    public function linkSuggestions(int $potId): array
    {
        $entries = array_values(array_filter($this->data()['rows'][$potId] ?? [], static fn (array $r) => null === $r['umsatz_id']));
        $assigned = $this->pots->assignments();
        $splits = $this->pots->splits();
        $used = array_flip(array_filter(array_column($this->pots->entries(), 'umsatz_id')));
        $out = [];
        $candidates = $this->hibiscus->transactionsWithAmounts(array_values(array_unique(array_column($entries, 'amount'))));
        foreach ($entries as $e) {
            $best = null;
            foreach ($candidates as $tx) {
                $id = $tx['id'];
                $pot = $assigned[$id]['pot_id'] ?? null;
                $days = abs((new \DateTimeImmutable($tx['datum']))->diff(new \DateTimeImmutable($e['date']))->days);
                if (abs($tx['betrag'] - $e['amount']) >= 0.005 || $days > self::LINK_DAYS || isset($used[$id]) || isset($splits[$id]) || (null !== $pot && $pot !== $potId)) {
                    continue;
                }
                if (null === $best || $days < $best[0]) {
                    $best = [$days, $tx];
                }
            }
            if (null !== $best) {
                $out[$e['entry_id']] = $best[1];
                $used[$best[1]['id']] = true; // eine Buchung nur einmal vorschlagen
            }
        }

        return $out;
    }

    /** @param list<array<string, mixed>> $rows */
    private static function sum(array $rows): float
    {
        return array_sum(array_map(static fn (array $r) => (int) round($r['amount'] * 100), $rows)) / 100;
    }

    /** @return array<string, mixed> */
    private function data(): array
    {
        if (null !== $this->data) {
            return $this->data;
        }
        $pots = $this->pots->all();
        $data = ['rows' => [], 'foreign' => [], 'flows' => [], 'missing' => []];
        if ([] === $pots) {
            return $this->data = $data;
        }
        $this->rules->run();
        $assigned = array_filter(array_map(static fn (array $a) => $a['pot_id'], $this->pots->assignments()));
        $splits = $this->pots->splits();
        $ids = array_keys($assigned);
        foreach ($splits as $id => $parts) {
            if ([] !== array_filter(array_column($parts, 'pot_id'))) {
                $ids[] = $id;
            }
        }
        $ids = array_values(array_unique($ids));
        $entries = $this->pots->entries();
        $linked = [];
        foreach ($entries as $e) {
            if (null !== $e['umsatz_id']) {
                $linked[$e['umsatz_id']] = $e;
            }
        }

        $booked = $this->hibiscus->transactionsByIds($ids);
        $counted = [];
        foreach ($ids as $id) {
            $tx = $booked[$id] ?? null;
            if (null === $tx) {
                foreach (array_unique(array_filter([$assigned[$id] ?? null, ...array_column($splits[$id] ?? [], 'pot_id')])) as $pot) {
                    $data['missing'][$pot] = ($data['missing'][$pot] ?? 0) + 1;
                }
                continue;
            }
            if ($tx['pending']) {
                continue; // steckt noch nicht im Kontostand
            }
            $perPot = [];
            foreach (TxParts::resolve($tx['betrag'], null, $assigned[$id] ?? null, $splits[$id] ?? []) as $part) {
                if (null !== $part['pot']) {
                    $perPot[$part['pot']] = round(($perPot[$part['pot']] ?? 0.0) + $part['amount'], 2);
                }
            }
            foreach ($perPot as $pot => $amount) {
                $counted[$pot][$id] = true;
                $link = $linked[$id] ?? null;
                $data['rows'][$pot][] = ['date' => $tx['datum'], 'amount' => $amount, 'umsatz_id' => $id, 'entry_id' => null !== $link && $link['pot_id'] === $pot ? $link['id'] : null,
                    'name' => $tx['empfaenger_name'] ?: ($tx['art'] ?: 'Buchung'), 'text' => $tx['zweck_full'], 'partial' => abs($amount - $tx['betrag']) >= 0.005,
                    'linked_text' => null !== $link && $link['pot_id'] === $pot ? $link['text'] : null];
                if ($pots[$pot]['is_foreign']) {
                    $data['foreign'][$id] = round(($data['foreign'][$id] ?? 0.0) + $amount, 2);
                    $data['flows'][] = [$tx['datum'], $amount];
                }
            }
        }
        foreach ($entries as $e) {
            // Verknüpft zählt nur die Buchung, solange sie in diesem Topf liegt
            if (null !== $e['umsatz_id'] && isset($counted[$e['pot_id']][$e['umsatz_id']])) {
                continue;
            }
            $data['rows'][$e['pot_id']][] = ['date' => $e['booked_on'], 'amount' => (float) $e['amount'], 'umsatz_id' => null, 'entry_id' => $e['id'],
                'name' => $e['text'], 'text' => '', 'partial' => false, 'linked_text' => null];
        }
        foreach ($data['rows'] as &$rows) {
            usort($rows, static fn (array $a, array $b) => [$a['date'], $a['umsatz_id'] ?? 0, $a['entry_id'] ?? 0] <=> [$b['date'], $b['umsatz_id'] ?? 0, $b['entry_id'] ?? 0]);
        }
        unset($rows);

        return $this->data = $data;
    }
}
