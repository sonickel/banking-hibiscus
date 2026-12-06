<?php

declare(strict_types=1);

namespace App\Hibiscus;

use Symfony\Component\Validator\Constraints as Assert;

/** Such- und Filterkriterien für die Umsatzliste (aus der Query-String gemappt). */
final class TransactionQuery
{
    public function __construct(
        #[Assert\Length(max: 100)]
        public ?string $search = null,
        #[Assert\Positive]
        public ?int $accountId = null,
        public ?\DateTimeImmutable $from = null,
        public ?\DateTimeImmutable $to = null,
        #[Assert\Choice(choices: ['', 'in', 'out'])]
        public ?string $direction = null,
        #[Assert\Range(min: 1, max: 100000)]
        public int $page = 1,
    ) {
    }
}
