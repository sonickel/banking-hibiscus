<?php

declare(strict_types=1);

namespace App\Sync;

use App\Hibiscus\HibiscusReader;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception as DBALException;

/**
 * Merkt sich beim Klick auf "Jetzt abrufen" die Kontostände und die letzte Umsatz-ID.
 * Die Übersicht zeigt danach, was sich seitdem geändert hat.
 */
final class SyncSnapshot
{
    private const KEY = 'sync.snapshot';

    public function __construct(private readonly Connection $connection, private readonly HibiscusReader $hibiscus)
    {
    }

    public function take(): void
    {
        $saldo = [];
        foreach ($this->hibiscus->accounts() as $a) {
            $saldo[(int) $a['id']] = (float) $a['saldo'];
        }
        $value = json_encode(['at' => date('Y-m-d H:i:s'), 'max_id' => $this->hibiscus->maxTransactionId(), 'saldo' => $saldo]);
        try {
            $this->connection->executeStatement('REPLACE INTO app_state (name, value, updated_at) VALUES (?, ?, NOW())', [self::KEY, $value]);
        } catch (DBALException) {
        }
    }

    /**
     * @return array{at: string, accounts: list<array{account: array<string, mixed>, before: float, after: float, delta: float}>, new: list<array<string, mixed>>, income: float, expense: float}|null
     */
    public function changes(): ?array
    {
        try {
            $raw = $this->connection->fetchOne('SELECT value FROM app_state WHERE name = ?', [self::KEY]);
        } catch (DBALException) {
            return null;
        }
        $snap = false === $raw ? null : json_decode((string) $raw, true);
        if (!\is_array($snap)) {
            return null;
        }
        $accounts = [];
        foreach ($this->hibiscus->accounts() as $a) {
            $before = $snap['saldo'][(string) $a['id']] ?? $snap['saldo'][(int) $a['id']] ?? null;
            $after = (float) $a['saldo'];
            if (null !== $before && abs($after - (float) $before) >= 0.005) {
                $accounts[] = ['account' => $a, 'before' => (float) $before, 'after' => $after, 'delta' => round($after - (float) $before, 2)];
            }
        }
        $new = $this->hibiscus->transactionsAfterId((int) $snap['max_id']);
        $income = array_sum(array_filter(array_map(static fn ($t) => (float) $t['betrag'], $new), static fn ($v) => $v > 0));
        $expense = array_sum(array_filter(array_map(static fn ($t) => (float) $t['betrag'], $new), static fn ($v) => $v < 0));

        return ['at' => (string) $snap['at'], 'accounts' => $accounts, 'new' => $new, 'income' => $income, 'expense' => $expense];
    }
}
