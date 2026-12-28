<?php

declare(strict_types=1);

namespace App\Loan;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception as DBALException;

/** Basisdaten der Kredite (App-Schema). */
final class LoanRepository
{
    public function __construct(private readonly Connection $connection)
    {
    }

    /** @return list<array<string, mixed>> */
    public function all(): array
    {
        try {
            return $this->connection->fetchAllAssociative('SELECT * FROM loan ORDER BY start_date, id');
        } catch (DBALException) {
            return []; // vor der Migration
        }
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        return $this->connection->fetchAssociative('SELECT * FROM loan WHERE id = ?', [$id]) ?: null;
    }

    /** @param array{konto_id: ?int, name: string, principal: string, interest_rate: string, monthly_rate: string, start_date: string, fixed_until: ?string, planned_extra: ?string, planned_extra_month: int, note: ?string} $data */
    public function save(?int $id, array $data): int
    {
        if (null !== $data['konto_id']) {
            // Ein Konto gehört zu höchstens einem Kredit
            $this->connection->executeStatement('UPDATE loan SET konto_id = NULL WHERE konto_id = ? AND id <> ?', [$data['konto_id'], $id ?? 0]);
        }
        if (null === $id) {
            $this->connection->insert('loan', $data + ['created_at' => (new \DateTimeImmutable())->format('Y-m-d H:i:s')]);

            return (int) $this->connection->lastInsertId();
        }
        $this->connection->update('loan', $data, ['id' => $id]);

        return $id;
    }

    public function delete(int $id): void
    {
        $this->connection->delete('loan', ['id' => $id]);
    }
}
