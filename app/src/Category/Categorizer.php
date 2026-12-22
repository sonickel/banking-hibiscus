<?php

declare(strict_types=1);

namespace App\Category;

use App\Hibiscus\HibiscusReader;
use Psr\Cache\CacheItemPoolInterface;

/**
 * Wendet die Regeln auf alle Umsätze an. Läuft nur, wenn neue Umsätze oder geänderte Regeln
 * dazugekommen sind; von Hand gesetzte Kategorien bleiben immer erhalten.
 */
final class Categorizer
{
    public function __construct(
        private readonly HibiscusReader $hibiscus,
        private readonly CategoryRepository $categories,
        private readonly CacheItemPoolInterface $cacheApp,
    ) {
    }

    /** @return int Anzahl Umsätze mit geänderter Kategorie, -1 wenn nichts zu tun war */
    public function run(bool $force = false): int
    {
        $fingerprint = hash('sha256', $this->hibiscus->transactionsFingerprint().'|'.$this->categories->rulesFingerprint());
        $item = $this->cacheApp->getItem('categorizer.fingerprint');
        if (!$force && $item->isHit() && $item->get() === $fingerprint) {
            return -1;
        }

        $matcher = new RuleMatcher($this->categories->rules(), $this->hibiscus->ownIbans());
        $current = $this->categories->allAssignments();
        $changed = 0;
        foreach ($this->hibiscus->transactionsForRules() as $tx) {
            $id = (int) $tx['id'];
            $now = $current[$id] ?? null;
            if (\in_array($now['source'] ?? null, ['manual', 'receipt'], true)) {
                continue;
            }
            $hit = $matcher->match($tx);
            $cat = $hit['category_id'] ?? null;
            $rule = $hit['rule_id'] ?? null;
            if (null === $now && null === $cat) {
                continue;
            }
            if (null !== $now && $now['category_id'] === $cat && $now['rule_id'] === $rule) {
                continue;
            }
            $this->categories->setRuleResult($id, $cat, $rule);
            if (($now['category_id'] ?? null) !== $cat) {
                ++$changed;
            }
        }

        $this->cacheApp->save($item->set($fingerprint));

        return $changed;
    }
}
