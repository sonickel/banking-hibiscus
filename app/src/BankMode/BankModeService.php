<?php

declare(strict_types=1);

namespace App\BankMode;

/**
 * Schnittstelle zur Umschaltung von Hibiscus (Server <-> Fenster).
 *
 * Die Web-App läuft als www-data und darf nichts direkt steuern. Sie legt nur eine
 * Anfrage-Datei mit "gui" oder "server" ab; docker/bin/modectl (root) prüft und führt aus.
 * Den Zustand schreibt modectl in ein eigenes Verzeichnis, in das www-data nicht schreiben darf.
 */
final class BankModeService
{
    public function __construct(
        private readonly string $bankModeDir,
        private readonly string $bankModeStateFile,
    ) {
    }

    public function current(): BankMode
    {
        $file = $this->bankModeStateFile;
        if (!is_file($file) || !is_readable($file)) {
            return new BankMode(BankMode::UNKNOWN);
        }
        try {
            $data = json_decode((string) file_get_contents($file, length: 4096), true, 4, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return new BankMode(BankMode::UNKNOWN);
        }
        $mode = \in_array($data['mode'] ?? null, [BankMode::SERVER, BankMode::GUI, BankMode::SWITCHING], true) ? $data['mode'] : BankMode::UNKNOWN;
        $since = isset($data['since']) && \is_int($data['since']) ? new \DateTimeImmutable('@'.$data['since']) : null;

        return new BankMode($mode, $since?->setTimezone(new \DateTimeZone(date_default_timezone_get())), (int) ($data['guiMaxSeconds'] ?? 1800));
    }

    public function requestGui(): void
    {
        $this->writeRequest(BankMode::GUI);
    }

    public function requestServer(): void
    {
        $this->writeRequest(BankMode::SERVER);
    }

    private function writeRequest(string $mode): void
    {
        if (!is_dir($this->bankModeDir) && !mkdir($this->bankModeDir, 0770, true) && !is_dir($this->bankModeDir)) {
            throw new \RuntimeException('Verzeichnis für die Umschaltung fehlt.');
        }
        $tmp = tempnam($this->bankModeDir, '.req');
        if (false === $tmp || false === file_put_contents($tmp, $mode) || !rename($tmp, $this->bankModeDir.'/request')) {
            throw new \RuntimeException('Umschaltung konnte nicht angefordert werden.');
        }
    }
}
