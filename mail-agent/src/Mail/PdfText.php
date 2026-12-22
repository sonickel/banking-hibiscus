<?php

declare(strict_types=1);

namespace MailAgent\Mail;

/** Text aus einer PDF-Datei über pdftotext (Paket poppler-utils). */
final class PdfText
{
    private static ?bool $available = null;

    public static function available(): bool
    {
        if (null === self::$available) {
            exec('command -v pdftotext 2>/dev/null', $out, $code);
            self::$available = 0 === $code;
        }

        return self::$available;
    }

    public static function extract(string $bytes, int $timeoutSeconds = 20): string
    {
        if (!self::available()) {
            return '';
        }
        $tmp = tempnam(sys_get_temp_dir(), 'beleg');
        if (false === $tmp) {
            return '';
        }
        try {
            file_put_contents($tmp, $bytes);
            $cmd = ['timeout', (string) $timeoutSeconds, 'pdftotext', '-layout', '-enc', 'UTF-8', '-l', '5', $tmp, '-'];
            $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
            if (!\is_resource($proc)) {
                return '';
            }
            $text = (string) stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            proc_close($proc);
        } finally {
            @unlink($tmp);
        }

        return mb_substr(trim($text), 0, 20000);
    }
}
