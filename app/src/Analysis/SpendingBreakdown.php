<?php

declare(strict_types=1);

namespace App\Analysis;

use App\Category\CategoryRepository;
use App\Category\DefaultCategories;
use App\Category\TxParts;
use App\Hibiscus\HibiscusReader;
use App\Pot\PotRepository;
use App\Pot\PotRuleRunner;

/**
 * Ausgaben je Ober- bzw. Unterkategorie in einem Zeitraum (für das Tortendiagramm).
 * Aufgeteilte Buchungen zählen mit ihren Teilbeträgen. Umbuchungen und Sparen zählen nicht als Ausgabe,
 * Erstattungen in einer Ausgabenkategorie mindern sie. Was in einem Topf für andere liegt, zählt nicht.
 */
final class SpendingBreakdown
{
    public const NONE = 0;
    private const NOT_SPENDING = [DefaultCategories::TRANSFER, DefaultCategories::SAVING];
    private const PALETTE = ['#0f766e', '#c2410c', '#1d4ed8', '#7c3aed', '#db2777', '#65a30d', '#b45309', '#0891b2', '#dc2626', '#475569', '#ca8a04', '#4f46e5'];

    public function __construct(
        private readonly HibiscusReader $hibiscus,
        private readonly CategoryRepository $categories,
        private readonly PotRepository $pots,
        private readonly PotRuleRunner $potRules,
    ) {
    }

    /**
     * @param ?int $group null = Oberkategorien, sonst Unterkategorien dieser Gruppe
     *
     * @return array{slices: list<array{id: int, name: string, color: string, amount: float, share: float, count: int, drill: bool}>, total: float}
     */
    public function build(?\DateTimeImmutable $from, ?\DateTimeImmutable $to, ?int $group = null): array
    {
        $all = $this->categories->all();
        $assign = $this->categories->allAssignments();
        $this->potRules->run();
        $foreign = array_filter($this->pots->all(), static fn (array $p) => $p['is_foreign']);
        $potOf = $this->pots->assignments();
        $splits = $this->pots->splits();

        $sums = [];
        $counts = [];
        foreach ($this->hibiscus->transactionsSince($from ?? new \DateTimeImmutable('1970-01-01')) as $tx) {
            if (null !== $to && $tx['datum'] > $to->format('Y-m-d')) {
                break;
            }
            $sign = $tx['betrag'] < 0 ? 1 : -1; // Ausgabe positiv, Erstattung negativ
            foreach (TxParts::resolve($tx['betrag'], $assign[$tx['id']]['category_id'] ?? null, $potOf[$tx['id']]['pot_id'] ?? null, $splits[$tx['id']] ?? []) as $part) {
                if (isset($foreign[$part['pot'] ?? 0])) {
                    continue;
                }
                [$cat, $amount] = [$part['category'], abs($part['amount'])];
                $c = null !== $cat ? ($all[$cat] ?? null) : null;
                if (null === $c) {
                    if ($sign < 0) {
                        continue; // unbekannte Eingänge sind keine Erstattungen
                    }
                    $key = self::NONE;
                } else {
                    $top = $c['parent_id'] ?? $c['id'];
                    $kind = $all[$top]['kind'] ?? $c['kind'];
                    if ('expense' !== $kind || \in_array($c['id'], self::NOT_SPENDING, true)) {
                        continue;
                    }
                    if (null !== $group && $top !== $group) {
                        continue;
                    }
                    $key = null === $group ? $top : $c['id'];
                }
                if (null !== $group && self::NONE === $key) {
                    continue;
                }
                $sums[$key] = ($sums[$key] ?? 0.0) + $sign * $amount;
                $counts[$key] = ($counts[$key] ?? 0) + 1;
            }
        }

        $sums = array_filter($sums, static fn (float $v) => $v >= 0.005);
        arsort($sums);
        $total = array_sum($sums);
        $slices = [];
        $i = 0;
        foreach ($sums as $id => $amount) {
            $c = $all[$id] ?? null;
            $color = self::NONE === $id ? '#cbd5e1' : (null === $group ? ($c['color'] ?? '#64748b') : self::PALETTE[$i % \count(self::PALETTE)]);
            $slices[] = [
                'id' => (int) $id,
                'name' => self::NONE === $id ? 'Ohne Kategorie' : ($c['name'] ?? '?'),
                'color' => $color,
                'amount' => round($amount, 2),
                'share' => $total > 0 ? $amount / $total : 0.0,
                'count' => $counts[$id] ?? 0,
                'drill' => null === $group && self::NONE !== $id,
            ];
            ++$i;
        }

        return ['slices' => $slices, 'total' => round($total, 2)];
    }

    /**
     * SVG-Pfade eines Ringdiagramms (Mittelpunkt 100/100).
     *
     * @param list<array{share: float, color: string}> $slices
     *
     * @return list<string> Pfad-Daten je Stück
     */
    public static function donutPaths(array $slices, float $r = 90, float $inner = 56): array
    {
        $paths = [];
        $start = -M_PI / 2;
        foreach ($slices as $s) {
            $share = min($s['share'], 0.99999);
            $end = $start + $share * 2 * M_PI;
            $large = $share > 0.5 ? 1 : 0;
            $p = static fn (float $rad, float $a) => sprintf('%.3f %.3f', 100 + $rad * cos($a), 100 + $rad * sin($a));
            $paths[] = sprintf('M %s A %.1f %.1f 0 %d 1 %s L %s A %.1f %.1f 0 %d 0 %s Z',
                $p($r, $start), $r, $r, $large, $p($r, $end), $p($inner, $end), $inner, $inner, $large, $p($inner, $start));
            $start = $end;
        }

        return $paths;
    }
}
