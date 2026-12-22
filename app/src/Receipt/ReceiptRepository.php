<?php

declare(strict_types=1);

namespace App\Receipt;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception as DBALException;

/** Belege aus Mails (App-Schema). */
final class ReceiptRepository
{
    public const LINKED = 'linked';
    public const SUGGESTED = 'suggested';
    public const REJECTED = 'rejected';

    public function __construct(private readonly Connection $connection)
    {
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        $row = $this->connection->fetchAssociative('SELECT * FROM receipt WHERE id = ?', [$id]);

        return false === $row ? null : self::decode($row);
    }

    /** @return array<string, mixed>|null */
    public function findByMail(string $mailHash): ?array
    {
        $row = $this->connection->fetchAssociative('SELECT * FROM receipt WHERE mail_hash = ?', [$mailHash]);

        return false === $row ? null : self::decode($row);
    }

    /** @return list<array<string, mixed>> verknüpfte Belege einer Buchung */
    public function forTransaction(int $umsatzId): array
    {
        try {
            $rows = $this->connection->fetchAllAssociative(
                'SELECT * FROM receipt WHERE umsatz_id = ? AND status IN (?, ?) ORDER BY status, doc_date, id',
                [$umsatzId, self::LINKED, self::SUGGESTED],
            );
        } catch (DBALException) {
            return [];
        }

        return array_map(self::decode(...), $rows);
    }

    /** @return list<array<string, mixed>> */
    public function byStatus(string $status, int $limit = 200): array
    {
        try {
            $rows = $this->connection->fetchAllAssociative(
                'SELECT * FROM receipt WHERE status = ? ORDER BY COALESCE(doc_date, mail_date) DESC, id DESC LIMIT '.max(1, $limit),
                [$status],
            );
        } catch (DBALException) {
            return [];
        }

        return array_map(self::decode(...), $rows);
    }

    /** @return array<string, int> Anzahl je Status */
    public function counts(): array
    {
        try {
            $rows = $this->connection->fetchAllKeyValue('SELECT status, COUNT(*) FROM receipt GROUP BY status');
        } catch (DBALException) {
            return [];
        }

        return array_map('intval', $rows);
    }

    /**
     * Buchungen mit Beleg (verknüpft oder vorgeschlagen) und abgelehnte Mails je Buchung.
     *
     * @return array{done: array<int, true>, rejected: array<int, list<string>>}
     */
    public function bookingState(): array
    {
        $done = [];
        $rejected = [];
        try {
            foreach ($this->connection->fetchAllAssociative('SELECT umsatz_id, status, mail_hash FROM receipt WHERE umsatz_id IS NOT NULL') as $r) {
                if (self::REJECTED === $r['status']) {
                    $rejected[(int) $r['umsatz_id']][] = (string) $r['mail_hash'];
                } else {
                    $done[(int) $r['umsatz_id']] = true;
                }
            }
        } catch (DBALException) {
        }

        return ['done' => $done, 'rejected' => $rejected];
    }

    /** @param list<int> $ids @return array<int, int> Buchung => Anzahl verknüpfter Belege */
    public function countsForTransactions(array $ids): array
    {
        if ([] === $ids) {
            return [];
        }
        try {
            // Wert: 1 = Beleg ohne PDF, 2 = mindestens ein PDF vorhanden
            return array_map('intval', $this->connection->fetchAllKeyValue(
                'SELECT umsatz_id, 1 + MAX(pdf_file IS NOT NULL) FROM receipt WHERE status = ? AND umsatz_id IN (?) GROUP BY umsatz_id',
                [self::LINKED, $ids], [\Doctrine\DBAL\ParameterType::STRING, ArrayParameterType::INTEGER],
            ));
        } catch (DBALException) {
            return [];
        }
    }

    /** @return list<int> Buchungen, deren verknüpfter Beleg das Wort enthält (Händler, Artikel, Nummern) */
    public function transactionIdsMatching(string $word): array
    {
        try {
            return array_map('intval', $this->connection->fetchFirstColumn(
                'SELECT DISTINCT umsatz_id FROM receipt WHERE status = ? AND umsatz_id IS NOT NULL AND search_text LIKE ?',
                [self::LINKED, '%'.addcslashes(mb_strtolower($word), '%_\\').'%'],
            ));
        } catch (DBALException) {
            return [];
        }
    }

    /** @param array<string, mixed> $data */
    public function insert(array $data): int
    {
        $now = (new \DateTimeImmutable())->format('Y-m-d H:i:s');
        $this->connection->insert('receipt', $data + ['created_at' => $now, 'updated_at' => $now]);

        return (int) $this->connection->lastInsertId();
    }

    /** @param array<string, mixed> $data */
    public function update(int $id, array $data): void
    {
        $this->connection->update('receipt', $data + ['updated_at' => (new \DateTimeImmutable())->format('Y-m-d H:i:s')], ['id' => $id]);
    }

    public function setStatus(int $id, string $status): void
    {
        $this->update($id, ['status' => $status]);
    }

    public function delete(int $id): void
    {
        $this->connection->delete('receipt', ['id' => $id]);
    }

    /** @param array<string, mixed> $row @return array<string, mixed> */
    private static function decode(array $row): array
    {
        $items = json_decode((string) ($row['items'] ?? '[]'), true);
        $row['items'] = \is_array($items) ? $items : [];
        $row['id'] = (int) $row['id'];
        $row['umsatz_id'] = null === $row['umsatz_id'] ? null : (int) $row['umsatz_id'];

        return $row;
    }
}
