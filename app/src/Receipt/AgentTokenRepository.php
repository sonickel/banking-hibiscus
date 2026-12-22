<?php

declare(strict_types=1);

namespace App\Receipt;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception as DBALException;

/**
 * Schlüssel für den Mail-Dienst. Gespeichert wird nur der SHA-256-Hash; der Schlüssel selbst
 * wird beim Erzeugen genau einmal angezeigt.
 */
final class AgentTokenRepository
{
    public const PREFIX = 'bka_';

    public function __construct(private readonly Connection $connection)
    {
    }

    /** @return list<array<string, mixed>> */
    public function all(): array
    {
        try {
            return $this->connection->fetchAllAssociative('SELECT id, name, created_at, last_used_at, revoked_at FROM agent_token ORDER BY revoked_at IS NOT NULL, created_at DESC');
        } catch (DBALException) {
            return [];
        }
    }

    /** @return string der neue Schlüssel im Klartext */
    public function create(string $name): string
    {
        $token = self::PREFIX.bin2hex(random_bytes(24));
        $this->connection->insert('agent_token', [
            'name' => mb_substr($name, 0, 60),
            'token_hash' => hash('sha256', $token),
            'created_at' => (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
        ]);

        return $token;
    }

    public function revoke(int $id): void
    {
        $this->connection->executeStatement('UPDATE agent_token SET revoked_at = NOW() WHERE id = ? AND revoked_at IS NULL', [$id]);
    }

    /** Prüft einen Schlüssel und merkt sich die letzte Nutzung. @return int|null ID des Schlüssels */
    public function verify(string $token): ?int
    {
        if (!str_starts_with($token, self::PREFIX) || \strlen($token) !== \strlen(self::PREFIX) + 48) {
            return null;
        }
        $row = $this->connection->fetchAssociative(
            'SELECT id FROM agent_token WHERE token_hash = ? AND revoked_at IS NULL',
            [hash('sha256', $token)],
        );
        if (false === $row) {
            return null;
        }
        $this->connection->executeStatement('UPDATE agent_token SET last_used_at = NOW() WHERE id = ?', [$row['id']]);

        return (int) $row['id'];
    }
}
