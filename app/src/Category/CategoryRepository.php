<?php

declare(strict_types=1);

namespace App\Category;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

/**
 * Kategorien, Regeln, Zuordnungen und Aufteilungen. Liegt im Schema "app";
 * die Bankdaten in Hibiscus werden dabei nie verändert.
 */
final class CategoryRepository
{
    public function __construct(private readonly Connection $connection)
    {
    }

    /** @return array<int, array{id: int, parent_id: ?int, name: string, kind: string, color: string, path: string}> */
    public function all(): array
    {
        $rows = $this->connection->fetchAllAssociative('SELECT id, parent_id, name, kind, color FROM category ORDER BY sort, name');
        $byId = [];
        foreach ($rows as $r) {
            $byId[(int) $r['id']] = ['id' => (int) $r['id'], 'parent_id' => null === $r['parent_id'] ? null : (int) $r['parent_id'],
                'name' => (string) $r['name'], 'kind' => (string) $r['kind'], 'color' => (string) $r['color'], 'path' => (string) $r['name']];
        }
        foreach ($byId as $id => $c) {
            if (null !== $c['parent_id'] && isset($byId[$c['parent_id']])) {
                $byId[$id]['path'] = $byId[$c['parent_id']]['name'].' › '.$c['name'];
            }
        }

        return $byId;
    }

    /**
     * Gruppen mit ihren Unterkategorien, für Auswahllisten.
     *
     * @return list<array{group: array<string, mixed>, children: list<array<string, mixed>>}>
     */
    public function tree(): array
    {
        $all = $this->all();
        $tree = [];
        foreach ($all as $c) {
            if (null === $c['parent_id']) {
                $tree[$c['id']] = ['group' => $c, 'children' => []];
            }
        }
        foreach ($all as $c) {
            if (null !== $c['parent_id'] && isset($tree[$c['parent_id']])) {
                $tree[$c['parent_id']]['children'][] = $c;
            }
        }

        return array_values($tree);
    }

    public function exists(int $id): bool
    {
        return false !== $this->connection->fetchOne('SELECT 1 FROM category WHERE id = ?', [$id], [ParameterType::INTEGER]);
    }

    public function createCategory(string $name, ?int $parentId): int
    {
        $parent = null === $parentId ? null : $this->connection->fetchAssociative('SELECT kind, color FROM category WHERE id = ? AND parent_id IS NULL', [$parentId]);
        $this->connection->insert('category', [
            'parent_id' => $parent ? $parentId : null,
            'name' => $name,
            'kind' => $parent['kind'] ?? 'expense',
            'color' => $parent['color'] ?? '#6b7280',
            'sort' => (int) $this->connection->fetchOne('SELECT COALESCE(MAX(sort), 0) + 10 FROM category'),
        ]);

        return (int) $this->connection->lastInsertId();
    }

    /** @return list<array<string, mixed>> */
    public function rules(bool $withBuiltin = true): array
    {
        return $this->connection->fetchAllAssociative(
            'SELECT r.id, r.category_id, r.field, r.pattern, r.amount, r.purpose_contains, r.direction, r.priority, r.builtin, r.created_at, c.name AS category_name
               FROM category_rule r JOIN category c ON c.id = r.category_id'
            .($withBuiltin ? '' : ' WHERE r.builtin = 0').' ORDER BY r.builtin, r.priority DESC, r.created_at DESC, r.id DESC',
        );
    }

    public function addRule(int $categoryId, string $field, string $pattern, int $direction = 0, ?float $amount = null, ?string $purpose = null): int
    {
        $amount = null !== $amount ? number_format(abs($amount), 2, '.', '') : null;
        $purpose = null !== $purpose && '' !== trim($purpose) ? trim($purpose) : null;
        // Gleiche Regel nicht doppelt: vorhandene eigene Regel mit denselben Bedingungen umhängen
        $existing = $this->connection->fetchOne('SELECT id FROM category_rule WHERE builtin = 0 AND field = ? AND pattern = ? AND amount <=> ? AND purpose_contains <=> ?', [$field, $pattern, $amount, $purpose]);
        if (false !== $existing) {
            $this->connection->update('category_rule', ['category_id' => $categoryId, 'direction' => $direction], ['id' => (int) $existing]);

            return (int) $existing;
        }
        $this->connection->insert('category_rule', [
            'category_id' => $categoryId, 'field' => $field, 'pattern' => $pattern, 'direction' => $direction, 'amount' => $amount, 'purpose_contains' => $purpose,
            'priority' => 100, 'builtin' => 0, 'created_at' => (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
        ]);

        return (int) $this->connection->lastInsertId();
    }

    public function deleteRule(int $id): void
    {
        $this->connection->delete('category_rule', ['id' => $id]);
    }

    /**
     * Zuordnungen für die angegebenen Umsätze.
     *
     * @param list<int> $ids
     *
     * @return array<int, array{category_id: ?int, source: ?string, note: ?string, splits: int}>
     */
    public function metaFor(array $ids): array
    {
        if ([] === $ids) {
            return [];
        }
        $rows = $this->connection->fetchAllAssociative(
            'SELECT m.umsatz_id, m.category_id, m.source, m.note,
                    (SELECT COUNT(*) FROM tx_split s WHERE s.umsatz_id = m.umsatz_id) AS splits
               FROM tx_meta m WHERE m.umsatz_id IN (?)',
            [$ids], [ArrayParameterType::INTEGER],
        );
        $out = [];
        foreach ($rows as $r) {
            $out[(int) $r['umsatz_id']] = ['category_id' => null === $r['category_id'] ? null : (int) $r['category_id'],
                'source' => $r['source'], 'note' => $r['note'], 'splits' => (int) $r['splits']];
        }

        return $out;
    }

    /** @return array<int, array{category_id: ?int, source: ?string, rule_id: ?int}> alle Zuordnungen (für die Regel-Auswertung) */
    public function allAssignments(): array
    {
        $out = [];
        foreach ($this->connection->fetchAllAssociative('SELECT umsatz_id, category_id, source, rule_id FROM tx_meta') as $r) {
            $out[(int) $r['umsatz_id']] = ['category_id' => null === $r['category_id'] ? null : (int) $r['category_id'],
                'source' => $r['source'], 'rule_id' => null === $r['rule_id'] ? null : (int) $r['rule_id']];
        }

        return $out;
    }

    /**
     * Umsatz-IDs einer Kategorie (inkl. Unterkategorien und Aufteilungen).
     *
     * @return list<int>
     */
    public function idsForCategory(int $categoryId): array
    {
        $cats = $this->connection->fetchFirstColumn('SELECT id FROM category WHERE id = ? OR parent_id = ?', [$categoryId, $categoryId]);
        if ([] === $cats) {
            return [];
        }

        return array_map('intval', $this->connection->fetchFirstColumn(
            'SELECT umsatz_id FROM tx_meta WHERE category_id IN (?) UNION SELECT umsatz_id FROM tx_split WHERE category_id IN (?)',
            [$cats, $cats], [ArrayParameterType::INTEGER, ArrayParameterType::INTEGER],
        ));
    }

    /** @return list<int> Umsätze, die eine Kategorie oder Aufteilung haben */
    public function categorizedIds(): array
    {
        return array_map('intval', $this->connection->fetchFirstColumn(
            'SELECT umsatz_id FROM tx_meta WHERE category_id IS NOT NULL UNION SELECT umsatz_id FROM tx_split',
        ));
    }

    /** Ergebnis einer Regel setzen; eine von Hand gesetzte Kategorie bleibt unangetastet. */
    public function setRuleResult(int $umsatzId, ?int $categoryId, ?int $ruleId): void
    {
        $now = (new \DateTimeImmutable())->format('Y-m-d H:i:s');
        $this->connection->executeStatement(
            "INSERT INTO tx_meta (umsatz_id, category_id, source, rule_id, updated_at) VALUES (?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE
                category_id = IF(source IN ('manual', 'receipt'), category_id, VALUES(category_id)),
                rule_id = IF(source IN ('manual', 'receipt'), rule_id, VALUES(rule_id)),
                source = IF(source IN ('manual', 'receipt'), source, VALUES(source)),
                updated_at = VALUES(updated_at)",
            [$umsatzId, $categoryId, null === $categoryId ? null : 'rule', $ruleId, $now],
        );
    }

    /** Von Hand zuordnen; null bei Kategorie = wieder den Regeln überlassen. */
    /**
     * Kategorie aus den Artikeln eines Belegs. Eine von Hand gesetzte Kategorie bleibt; null nimmt sie zurück
     * (dann gilt wieder die Regel).
     */
    public function setFromReceipt(int $umsatzId, ?int $categoryId): void
    {
        if (null === $categoryId) {
            $this->connection->executeStatement("UPDATE tx_meta SET source = NULL, category_id = NULL WHERE umsatz_id = ? AND source = 'receipt'", [$umsatzId]);

            return;
        }
        $this->connection->executeStatement(
            "INSERT INTO tx_meta (umsatz_id, category_id, source, rule_id, updated_at) VALUES (?, ?, 'receipt', NULL, NOW())
             ON DUPLICATE KEY UPDATE
                category_id = IF(source = 'manual', category_id, VALUES(category_id)),
                rule_id = IF(source = 'manual', rule_id, NULL),
                source = IF(source = 'manual', source, 'receipt'),
                updated_at = VALUES(updated_at)",
            [$umsatzId, $categoryId],
        );
    }

    public function setManual(int $umsatzId, ?int $categoryId, ?string $note): void
    {
        $now = (new \DateTimeImmutable())->format('Y-m-d H:i:s');
        $this->connection->executeStatement(
            'INSERT INTO tx_meta (umsatz_id, category_id, source, rule_id, note, updated_at) VALUES (?, ?, ?, NULL, ?, ?)
             ON DUPLICATE KEY UPDATE category_id = VALUES(category_id), source = VALUES(source), rule_id = NULL,
                                     note = VALUES(note), updated_at = VALUES(updated_at)',
            [$umsatzId, $categoryId, null === $categoryId ? null : 'manual', $note, $now],
        );
    }

    /** Nur die Notiz ändern; woher die Kategorie kommt (Regel, Beleg, Hand), bleibt. */
    public function setNote(int $umsatzId, ?string $note): void
    {
        $this->connection->executeStatement(
            'INSERT INTO tx_meta (umsatz_id, note, updated_at) VALUES (?, ?, NOW()) ON DUPLICATE KEY UPDATE note = VALUES(note), updated_at = VALUES(updated_at)',
            [$umsatzId, $note],
        );
    }

    /** @return list<array{id: int, category_id: ?int, pot_id: ?int, amount: string, note: ?string}> */
    public function splits(int $umsatzId): array
    {
        return array_map(static fn (array $r) => ['id' => (int) $r['id'], 'category_id' => null === $r['category_id'] ? null : (int) $r['category_id'],
            'pot_id' => null === $r['pot_id'] ? null : (int) $r['pot_id'], 'amount' => (string) $r['amount'], 'note' => $r['note']],
            $this->connection->fetchAllAssociative('SELECT id, category_id, pot_id, amount, note FROM tx_split WHERE umsatz_id = ? ORDER BY id', [$umsatzId]));
    }

    /** @param list<array{category_id: ?int, pot_id: ?int, amount: string, note: ?string}> $splits */
    public function replaceSplits(int $umsatzId, array $splits): void
    {
        $this->connection->transactional(function (Connection $c) use ($umsatzId, $splits): void {
            $c->delete('tx_split', ['umsatz_id' => $umsatzId]);
            foreach ($splits as $s) {
                $c->insert('tx_split', ['umsatz_id' => $umsatzId, 'category_id' => $s['category_id'], 'pot_id' => $s['pot_id'], 'amount' => $s['amount'], 'note' => $s['note']]);
            }
        });
    }

    /** Ändert sich, sobald Regeln hinzukommen, wegfallen oder umgehängt werden. */
    public function rulesFingerprint(): string
    {
        return (string) json_encode($this->connection->fetchNumeric('SELECT COUNT(*), COALESCE(MAX(id), 0), COALESCE(SUM(category_id * 7 + direction + CHAR_LENGTH(pattern) + COALESCE(amount, 0) * 13 + COALESCE(CHAR_LENGTH(purpose_contains), 0) * 3), 0) FROM category_rule'));
    }
}
