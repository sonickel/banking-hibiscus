<?php

declare(strict_types=1);

namespace App\Loan;

use App\Hibiscus\HibiscusReader;

/** Bausparverträge mit erkannten Sparraten auswerten. */
final class BausparOverview
{
    public function __construct(private readonly BausparRepository $repo, private readonly HibiscusReader $hibiscus)
    {
    }

    /** @return list<array<string, mixed>> */
    public function build(): array
    {
        $today = new \DateTimeImmutable('today');
        $available = $this->hibiscus->isAvailable();

        return array_map(fn (array $c) => BausparCalculator::evaluate($c,
            $available ? $this->hibiscus->debitsMatching((string) $c['match_text'], (new \DateTimeImmutable((string) $c['balance_date']))->modify('-13 months')->format('Y-m-d')) : [],
            $today), $this->repo->all());
    }
}
