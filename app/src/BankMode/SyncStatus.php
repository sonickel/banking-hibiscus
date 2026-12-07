<?php

declare(strict_types=1);

namespace App\BankMode;

/** Zustand des automatischen Abrufs im Hibiscus-Server, geschrieben von docker/bin/modectl. */
final class SyncStatus
{
    public const SCHEDULED = 'scheduled';
    public const RUNNING = 'running';
    public const STOPPED = 'stopped';
    /** Kein automatischer Abruf eingestellt (HIBISCUS_AUTO_SYNC=false): nur über "Jetzt abrufen". */
    public const MANUAL = 'manual';
    public const UNKNOWN = 'unknown';

    public function __construct(
        public readonly string $scheduler = self::UNKNOWN,
        public readonly ?string $next = null,
    ) {
    }

    public function isStopped(): bool
    {
        return self::STOPPED === $this->scheduler;
    }

    public function isManual(): bool
    {
        return self::MANUAL === $this->scheduler;
    }

    public function isRunning(): bool
    {
        return self::RUNNING === $this->scheduler;
    }
}
