<?php

declare(strict_types=1);

namespace App\Pot;

use Doctrine\DBAL\Connection;

/** Töpfe, ihre Regeln, Einträge von Hand und die Zuordnung ganzer Buchungen (nur App-Schema). */
final class PotRepository
{
    public function __construct(private readonly Connection $connection)
    {
    }

    /** @return array<int, array{id: int, name: string, is_foreign: bool, note: ?string, archived: bool}> */
    public function all(): array
    {
        $out = [];
        foreach ($this->connection->fetchAllAssociative('SELECT id, name, is_foreign, note, archived FROM pot ORDER BY archived, name, id') as $r) {
            $out[(int) $r['id']] = ['id' => (int) $r['id'], 'name' => (string) $r['name'], 'is_foreign' => (bool) $r['is_foreign'],
                'note' => $r['note'], 'archived' => (bool) $r['archived']];
        }

        return $out;
    }

    public function create(string $name, bool $foreign, ?string $note): int
    {
        $this->connection->insert('pot', ['name' => $name, 'is_foreign' => (int) $foreign, 'note' => $note, 'created_at' => self::now()]);

        return (int) $this->connection->lastInsertId();
    }

    public function update(int $id, string $name, bool $foreign, ?string $note): void
    {
        $this->connection->update('pot', ['name' => $name, 'is_foreign' => (int) $foreign, 'note' => $note], ['id' => $id]);
    }

    /** Teilbeträge bleiben als Aufteilung erhalten, nur ohne Topf. */
    public function delete(int $id): void
    {
        $this->connection->delete('pot', ['id' => $id]);
    }

    /** Ein archivierter Topf bekommt nichts Neues mehr: Seine Regeln enden, das bisher Zugeordnete bleibt. */
    public function setArchived(int $id, bool $archived): void
    {
        $this->connection->transactional(function (Connection $c) use ($id, $archived): void {
            if ($archived) {
                $c->executeStatement("UPDATE tx_pot SET source = 'manual', rule_id = NULL WHERE pot_id = ?", [$id]);
                $c->delete('pot_rule', ['pot_id' => $id]);
            }
            $c->update('pot', ['archived' => (int) $archived], ['id' => $id]);
        });
    }

    /** @return array<int, array{pot_id: ?int, source: string, rule_id: ?int}> Umsatz-ID => Topf der ganzen Buchung */
    public function assignments(): array
    {
        $out = [];
        foreach ($this->connection->fetchAllAssociative('SELECT umsatz_id, pot_id, source, rule_id FROM tx_pot') as $r) {
            $out[(int) $r['umsatz_id']] = ['pot_id' => null === $r['pot_id'] ? null : (int) $r['pot_id'],
                'source' => (string) $r['source'], 'rule_id' => null === $r['rule_id'] ? null : (int) $r['rule_id']];
        }

        return $out;
    }

    /** @return array<int, list<array{category_id: ?int, pot_id: ?int, amount: string}>> Umsatz-ID => Teilbeträge */
    public function splits(): array
    {
        $out = [];
        foreach ($this->connection->fetchAllAssociative('SELECT umsatz_id, category_id, pot_id, amount FROM tx_split ORDER BY id') as $r) {
            $out[(int) $r['umsatz_id']][] = ['category_id' => null === $r['category_id'] ? null : (int) $r['category_id'],
                'pot_id' => null === $r['pot_id'] ? null : (int) $r['pot_id'], 'amount' => (string) $r['amount']];
        }

        return $out;
    }

    /**
     * Von Hand zuordnen; null = kein Topf, auch nicht per Regel. Unverändert bleibt unverändert,
     * damit ein Speichern der Kategorie eine Regel-Zuordnung nicht festschreibt.
     */
    public function assign(int $umsatzId, ?int $potId): void
    {
        $now = $this->connection->fetchAssociative('SELECT pot_id FROM tx_pot WHERE umsatz_id = ?', [$umsatzId]);
        $current = false === $now || null === $now['pot_id'] ? null : (int) $now['pot_id'];
        if ($current === $potId) {
            return;
        }
        $this->connection->executeStatement(
            "INSERT INTO tx_pot (umsatz_id, pot_id, source, rule_id) VALUES (?, ?, 'manual', NULL)
             ON DUPLICATE KEY UPDATE pot_id = VALUES(pot_id), source = 'manual', rule_id = NULL",
            [$umsatzId, $potId],
        );
    }

    /** Ergebnis einer Regel; von Hand Zugeordnetes bleibt. */
    public function setRuleResult(int $umsatzId, ?int $potId, ?int $ruleId): void
    {
        if (null === $potId) {
            $this->connection->delete('tx_pot', ['umsatz_id' => $umsatzId, 'source' => 'rule']);

            return;
        }
        $this->connection->executeStatement(
            "INSERT INTO tx_pot (umsatz_id, pot_id, source, rule_id) VALUES (?, ?, 'rule', ?)
             ON DUPLICATE KEY UPDATE
                pot_id = IF(source = 'manual', pot_id, VALUES(pot_id)),
                rule_id = IF(source = 'manual', rule_id, VALUES(rule_id))",
            [$umsatzId, $potId, $ruleId],
        );
    }

    /** @return list<array<string, mixed>> neueste zuerst; die neueste passende Regel gewinnt */
    public function rules(?int $potId = null): array
    {
        return $this->connection->fetchAllAssociative(
            'SELECT id, pot_id, field, pattern, direction, amount, purpose_contains, valid_from FROM pot_rule'
            .(null === $potId ? '' : ' WHERE pot_id = ?').' ORDER BY id DESC',
            null === $potId ? [] : [$potId],
        );
    }

    public function addRule(int $potId, string $field, string $pattern, int $direction, ?float $amount, ?string $purpose, \DateTimeImmutable $from): void
    {
        $this->connection->insert('pot_rule', [
            'pot_id' => $potId, 'field' => $field, 'pattern' => $pattern, 'direction' => $direction,
            'amount' => null === $amount ? null : number_format(abs($amount), 2, '.', ''),
            'purpose_contains' => null === $purpose || '' === $purpose ? null : $purpose,
            'valid_from' => $from->format('Y-m-d'), 'created_at' => self::now(),
        ]);
    }

    /** @param bool $keep Bisher zugeordnete Buchungen im Topf lassen */
    public function removeRule(int $potId, int $ruleId, bool $keep): void
    {
        $this->connection->transactional(static function (Connection $c) use ($potId, $ruleId, $keep): void {
            if ($keep) {
                $c->executeStatement("UPDATE tx_pot SET source = 'manual', rule_id = NULL WHERE rule_id = ? AND pot_id = ?", [$ruleId, $potId]);
            }
            $c->delete('pot_rule', ['id' => $ruleId, 'pot_id' => $potId]);
        });
    }

    /** @return list<array{id: int, pot_id: int, booked_on: string, amount: string, text: string, umsatz_id: ?int}> */
    public function entries(): array
    {
        return array_map(static fn (array $r) => ['id' => (int) $r['id'], 'pot_id' => (int) $r['pot_id'], 'booked_on' => (string) $r['booked_on'],
            'amount' => (string) $r['amount'], 'text' => (string) $r['text'], 'umsatz_id' => null === $r['umsatz_id'] ? null : (int) $r['umsatz_id']],
            $this->connection->fetchAllAssociative('SELECT id, pot_id, booked_on, amount, text, umsatz_id FROM pot_entry ORDER BY booked_on, id'));
    }

    public function addEntry(int $potId, \DateTimeImmutable $date, float $amount, string $text): void
    {
        $this->connection->insert('pot_entry', ['pot_id' => $potId, 'booked_on' => $date->format('Y-m-d'),
            'amount' => number_format($amount, 2, '.', ''), 'text' => $text, 'created_at' => self::now()]);
    }

    public function deleteEntry(int $potId, int $entryId): void
    {
        $this->connection->delete('pot_entry', ['id' => $entryId, 'pot_id' => $potId]);
    }

    /** Eintrag und Bankbuchung sind dasselbe Geld: Die Buchung kommt in den Topf, der Eintrag zählt nicht mehr extra. */
    public function link(int $potId, int $entryId, int $umsatzId): void
    {
        $this->connection->transactional(function (Connection $c) use ($potId, $entryId, $umsatzId): void {
            $this->assign($umsatzId, $potId);
            $c->update('pot_entry', ['umsatz_id' => $umsatzId], ['id' => $entryId, 'pot_id' => $potId]);
        });
    }

    public function unlink(int $potId, int $entryId): void
    {
        $this->connection->update('pot_entry', ['umsatz_id' => null], ['id' => $entryId, 'pot_id' => $potId]);
    }

    private static function now(): string
    {
        return (new \DateTimeImmutable())->format('Y-m-d H:i:s');
    }
}
