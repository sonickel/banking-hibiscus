<?php

declare(strict_types=1);

namespace App\Hibiscus;

/** Eigene Anzeigenamen für Konten (liegen im App-Schema, Hibiscus bleibt unverändert). */
interface AccountNames
{
    /** @return array<int, string> Hibiscus-Konto-ID => Anzeigename */
    public function all(): array;
}
