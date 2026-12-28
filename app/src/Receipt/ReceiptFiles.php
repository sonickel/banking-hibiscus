<?php

declare(strict_types=1);

namespace App\Receipt;

/**
 * PDF-Rechnungen der Belege. Liegen unter $DATA_DIR/receipts (im Container /data/receipts, mit im Backup),
 * Dateiname = zufällige ID, nie ein Name aus der Mail.
 */
final class ReceiptFiles
{
    public const MAX_BYTES = 8 * 1024 * 1024;

    public function __construct(private readonly string $receiptDir)
    {
    }

    public static function isPdf(string $bytes): bool
    {
        return str_starts_with($bytes, '%PDF-');
    }

    /** @return string Dateiname (ohne Pfad) */
    public function store(string $bytes): string
    {
        if (!self::isPdf($bytes) || \strlen($bytes) > self::MAX_BYTES) {
            throw new \InvalidArgumentException('Keine PDF-Datei oder zu groß');
        }
        if (!is_dir($this->receiptDir) && !mkdir($this->receiptDir, 0o750, true) && !is_dir($this->receiptDir)) {
            throw new \RuntimeException('Ablage für Belege fehlt');
        }
        $name = bin2hex(random_bytes(16)).'.pdf';
        if (false === file_put_contents($this->receiptDir.'/'.$name, $bytes, LOCK_EX)) {
            throw new \RuntimeException('PDF konnte nicht gespeichert werden');
        }
        @chmod($this->receiptDir.'/'.$name, 0o640);

        return $name;
    }

    public function path(string $name): ?string
    {
        if (!preg_match('/^[0-9a-f]{32}\.pdf$/', $name)) {
            return null;
        }
        $path = $this->receiptDir.'/'.$name;

        return is_file($path) ? $path : null;
    }

    public function remove(?string $name): void
    {
        if (null !== $name && null !== ($path = $this->path($name))) {
            @unlink($path);
        }
    }
}
