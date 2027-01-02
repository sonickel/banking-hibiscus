<?php

declare(strict_types=1);

namespace App\Pot;

use App\Category\RuleMatcher;
use App\Hibiscus\HibiscusReader;
use Psr\Cache\CacheItemPoolInterface;

/**
 * Ordnet Buchungen per Regel einem Topf zu. Läuft nur nach neuen Umsätzen oder geänderten Regeln.
 * Jede Regel gilt erst ab ihrem Datum, damit ein Anfangsbestand nicht durch ältere Buchungen doppelt zählt.
 */
final class PotRuleRunner
{
    public function __construct(
        private readonly HibiscusReader $hibiscus,
        private readonly PotRepository $pots,
        private readonly CacheItemPoolInterface $cacheApp,
    ) {
    }

    public function run(bool $force = false): int
    {
        $rules = $this->pots->rules();
        $fingerprint = hash('sha256', $this->hibiscus->transactionsFingerprint().'|'.json_encode($rules));
        $item = $this->cacheApp->getItem('pots.fingerprint');
        if (!$force && $item->isHit() && $item->get() === $fingerprint) {
            return 0;
        }

        $current = $this->pots->assignments();
        $changed = 0;
        foreach ($this->hibiscus->transactionsSince(new \DateTimeImmutable('1970-01-01')) as $tx) {
            $now = $current[$tx['id']] ?? null;
            if ('manual' === ($now['source'] ?? null) || 'EUR' !== $tx['waehrung']) {
                continue;
            }
            [$pot, $rule] = self::match($rules, $tx) ?? [null, null];
            if (($now['pot_id'] ?? null) === $pot && ($now['rule_id'] ?? null) === $rule) {
                continue;
            }
            $this->pots->setRuleResult($tx['id'], $pot, $rule);
            ++$changed;
        }
        $this->cacheApp->save($item->set($fingerprint));

        return $changed;
    }

    /**
     * @param list<array<string, mixed>> $rules
     * @param array<string, mixed>       $tx
     *
     * @return array{0: int, 1: int}|null Topf und Regel
     */
    public static function match(array $rules, array $tx): ?array
    {
        foreach ($rules as $r) {
            if (substr((string) $tx['datum'], 0, 10) < $r['valid_from']) {
                continue;
            }
            // Gleiche Bedingungen wie bei Kategorien, nur mit dem Topf als Ziel
            if (null !== (new RuleMatcher([['category_id' => $r['pot_id'], 'priority' => 0] + $r]))->match($tx)) {
                return [(int) $r['pot_id'], (int) $r['id']];
            }
        }

        return null;
    }
}
