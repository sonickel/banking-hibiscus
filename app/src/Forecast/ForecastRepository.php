<?php

declare(strict_types=1);

namespace App\Forecast;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception as DBALException;

/** Bestätigte/ignorierte Serien und geplante Einträge (App-Schema). */
final class ForecastRepository
{
    public const REPEATS = ['once' => 'einmalig', 'monthly' => 'monatlich', 'quarterly' => 'vierteljährlich', 'halfyearly' => 'halbjährlich', 'yearly' => 'jährlich'];

    public function __construct(private readonly Connection $connection)
    {
    }

    /** @return array<string, string> Serien-Schlüssel => confirmed|ignored */
    public function states(): array
    {
        try {
            $out = [];
            foreach ($this->connection->fetchAllAssociative('SELECT series_key, status FROM recurring_state') as $r) {
                $out[(string) $r['series_key']] = (string) $r['status'];
            }

            return $out;
        } catch (DBALException) {
            return [];
        }
    }

    public function setState(string $key, ?string $status): void
    {
        if (null === $status) {
            $this->connection->delete('recurring_state', ['series_key' => $key]);

            return;
        }
        $this->connection->executeStatement(
            'INSERT INTO recurring_state (series_key, status, updated_at) VALUES (?, ?, NOW())
             ON DUPLICATE KEY UPDATE status = VALUES(status), updated_at = VALUES(updated_at)',
            [mb_substr($key, 0, 191), $status],
        );
    }

    /** @return list<array<string, mixed>> */
    public function planned(): array
    {
        try {
            return $this->connection->fetchAllAssociative('SELECT * FROM planned_entry ORDER BY next_date, id');
        } catch (DBALException) {
            return [];
        }
    }

    public function addPlanned(string $name, float $amount, string $repeat, \DateTimeImmutable $next, ?\DateTimeImmutable $end): void
    {
        $this->connection->insert('planned_entry', [
            'name' => $name, 'amount' => number_format($amount, 2, '.', ''), 'repeat_every' => $repeat,
            'next_date' => $next->format('Y-m-d'), 'end_date' => $end?->format('Y-m-d'),
            'created_at' => (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
        ]);
    }

    public function deletePlanned(int $id): void
    {
        $this->connection->delete('planned_entry', ['id' => $id]);
    }
}
