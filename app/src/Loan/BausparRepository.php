<?php

declare(strict_types=1);

namespace App\Loan;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception as DBALException;

/** Bausparverträge (App-Schema). */
final class BausparRepository
{
    public function __construct(private readonly Connection $connection)
    {
    }

    /** @return list<array<string, mixed>> */
    public function all(): array
    {
        try {
            return $this->connection->fetchAllAssociative('SELECT * FROM bauspar ORDER BY id');
        } catch (DBALException) {
            return [];
        }
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        return $this->connection->fetchAssociative('SELECT * FROM bauspar WHERE id = ?', [$id]) ?: null;
    }

    /** @param array<string, mixed> $data */
    public function save(?int $id, array $data): int
    {
        if (null === $id) {
            $this->connection->insert('bauspar', $data + ['created_at' => (new \DateTimeImmutable())->format('Y-m-d H:i:s')]);

            return (int) $this->connection->lastInsertId();
        }
        $this->connection->update('bauspar', $data, ['id' => $id]);

        return $id;
    }

    public function delete(int $id): void
    {
        $this->connection->delete('bauspar', ['id' => $id]);
    }
}
