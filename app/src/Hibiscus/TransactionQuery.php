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
        /** Kategorie-Filter aus der URL: '' = alle, 'ohne' = ohne Kategorie, sonst ID */
        public string $category = '',
        /** @var list<int>|null nur diese Umsatz-IDs (vom Kategorie-Filter) */
        public ?array $onlyIds = null,
        /** @var list<int>|null diese Umsatz-IDs ausschließen */
        public ?array $excludeIds = null,
        /** Buchungen auf Darlehens- und Bausparkonten ausblenden (Übersicht) */
        public bool $excludeLoans = false,
        /** @var array<int, list<int>> je Suchwort (Index wie words()) Umsatz-IDs, deren Beleg das Wort enthält */
        public array $wordIds = [],
    ) {
        if (!\array_key_exists($this->sort, self::SORTS)) {
            $this->sort = 'datum';
        }
        $this->dir = 'asc' === $this->dir ? 'asc' : 'desc';
    }

    /** @return list<string> die Suchwörter (höchstens 6), wie sie die Suche auswertet */
    public static function words(?string $search): array
    {
        if (null === $search || '' === $search) {
            return [];
        }

        return \array_slice(preg_split('/\s+/u', mb_substr($search, 0, 100), -1, PREG_SPLIT_NO_EMPTY) ?: [], 0, 6);
    }
}
