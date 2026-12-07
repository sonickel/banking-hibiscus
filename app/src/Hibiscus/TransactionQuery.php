<?php

declare(strict_types=1);

namespace App\Hibiscus;

/** Such-, Filter- und Sortierkriterien für die Umsatzliste (aus dem Query-String gemappt). */
final class TransactionQuery
{
    /** Erlaubte Sortierspalten (Schlüssel aus der URL => SQL-Ausdruck). Nur diese landen im SQL. */
    public const SORTS = [
        'datum' => 'u.datum',
        'name' => 'u.empfaenger_name',
        'zweck' => 'u.zweck',
        'betrag' => 'u.betrag',
        'konto' => 'k.bezeichnung',
    ];

    public function __construct(
        public ?string $search = null,
        public ?int $accountId = null,
        public ?\DateTimeImmutable $from = null,
        public ?\DateTimeImmutable $to = null,
        public ?string $direction = null,
        public int $page = 1,
        public string $period = Period::ALL,
        public string $sort = 'datum',
        public string $dir = 'desc',
    ) {
        if (!\array_key_exists($this->sort, self::SORTS)) {
            $this->sort = 'datum';
        }
        $this->dir = 'asc' === $this->dir ? 'asc' : 'desc';
    }
}
