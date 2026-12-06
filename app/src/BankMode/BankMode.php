<?php

declare(strict_types=1);

namespace App\BankMode;

/** Zustand von Hibiscus im Container, geschrieben von docker/bin/modectl. */
final class BankMode
{
    public const SERVER = 'server';
    public const GUI = 'gui';
    public const SWITCHING = 'switching';
    public const UNKNOWN = 'unknown';

    public function __construct(
        public readonly string $mode,
        public readonly ?\DateTimeImmutable $since = null,
        public readonly int $guiMaxSeconds = 1800,
    ) {
    }

    public function isGui(): bool
    {
        return self::GUI === $this->mode;
    }

    public function guiEndsAt(): ?\DateTimeImmutable
    {
        return $this->isGui() && null !== $this->since ? $this->since->modify(sprintf('+%d seconds', $this->guiMaxSeconds)) : null;
    }
}
