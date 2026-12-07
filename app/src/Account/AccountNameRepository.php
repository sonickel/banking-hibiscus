<?php

declare(strict_types=1);

namespace App\Account;

use App\Hibiscus\AccountNames;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception as DBALException;

final class AccountNameRepository implements AccountNames
{
    /** @var array<int, string>|null */
    private ?array $cache = null;

    public function __construct(private readonly Connection $connection)
    {
    }

    public function all(): array
    {
        if (null === $this->cache) {
            try {
                $this->cache = [];
                foreach ($this->connection->fetchAllAssociative('SELECT konto_id, name FROM account_alias') as $r) {
                    $this->cache[(int) $r['konto_id']] = (string) $r['name'];
                }
            } catch (DBALException) {
                $this->cache = []; // Tabelle fehlt noch (vor der Migration)
            }
        }

        return $this->cache;
    }

    /** Leerer Name = wieder den Namen aus Hibiscus verwenden. */
    public function set(int $kontoId, ?string $name): void
    {
        $this->cache = null;
        if (null === $name || '' === $name) {
            $this->connection->delete('account_alias', ['konto_id' => $kontoId]);

            return;
        }
        $this->connection->executeStatement(
            'INSERT INTO account_alias (konto_id, name) VALUES (?, ?) ON DUPLICATE KEY UPDATE name = VALUES(name)',
            [$kontoId, $name],
        );
    }
}
