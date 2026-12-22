<?php

declare(strict_types=1);

namespace MailAgent\Thunderbird;

/**
 * Liest eine Thunderbird-mbox-Datei nur lesend und liefert jede Nachricht mit Position und Länge.
 * Nachrichten beginnen mit einer Zeile "From " am Zeilenanfang. Von Thunderbird gelöschte, aber noch nicht
 * komprimierte Nachrichten (X-Mozilla-Status mit Flag 0x0008) werden übersprungen.
 */
final class MboxReader
{
    private const EXPUNGED = 0x0008;
    public const MAX_MESSAGE = 30 * 1024 * 1024;

    /**
     * @return \Generator<array{offset: int, length: int, raw: string}> Nachrichten ab $start (ohne "From "-Zeile)
     */
    public static function messages(string $path, int $start = 0): \Generator
    {
        $fh = fopen($path, 'rb');
        if (false === $fh) {
            throw new \RuntimeException("Kann $path nicht lesen");
        }
        try {
            fseek($fh, $start);
            $msgStart = null;
            $buffer = '';
            $tooBig = false;
            while (true) {
                $pos = ftell($fh);
                $line = fgets($fh);
                // Trennzeile nur in der Form "From <absender> <Datum>"; "From …" im Text ist damit kein neuer Anfang
                $isSeparator = false !== $line && str_starts_with($line, 'From ') && (null === $msgStart || self::looksLikeSeparator($line));
                if (false === $line || $isSeparator) {
                    if (null !== $msgStart && !$tooBig && '' !== $buffer && !self::isExpunged($buffer)) {
                        yield ['offset' => $msgStart, 'length' => $pos - $msgStart, 'raw' => $buffer];
                    }
                    if (false === $line) {
                        break;
                    }
                    $msgStart = $pos;
                    $buffer = '';
                    $tooBig = false;
                    continue;
                }
                if (null === $msgStart) {
                    $msgStart = $pos; // Datei beginnt ohne "From "-Zeile
                }
                if (!$tooBig) {
                    $buffer .= $line;
                    if (\strlen($buffer) > self::MAX_MESSAGE) {
                        $tooBig = true;
                        $buffer = '';
                    }
                }
            }
        } finally {
            fclose($fh);
        }
    }

    /** Liest genau eine Nachricht an einer gemerkten Position. */
    public static function readAt(string $path, int $offset, int $length): string
    {
        $fh = fopen($path, 'rb');
        if (false === $fh) {
            throw new \RuntimeException("Kann $path nicht lesen");
        }
        try {
            fseek($fh, $offset);
            $raw = (string) fread($fh, min($length, self::MAX_MESSAGE));
        } finally {
            fclose($fh);
        }
        if (str_starts_with($raw, 'From ')) {
            $nl = strpos($raw, "\n");
            $raw = false === $nl ? '' : substr($raw, $nl + 1);
        }

        return $raw;
    }

    /** "From - Mon Jan  5 10:00:00 2026" oder "From absender@example.org Mon …" */
    private static function looksLikeSeparator(string $line): bool
    {
        return (bool) preg_match('/^From \S*\s+\w{3},?\s+\w{3}\s+\d{1,2}\s+\d{1,2}:\d{2}/', $line);
    }

    private static function isExpunged(string $raw): bool
    {
        $head = substr($raw, 0, 4096);
        if (preg_match('/^X-Mozilla-Status:\s*([0-9a-fA-F]{1,4})/mi', $head, $m)) {
            return 0 !== (hexdec($m[1]) & self::EXPUNGED);
        }

        return false;
    }
}
