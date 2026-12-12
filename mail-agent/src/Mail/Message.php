<?php

declare(strict_types=1);

namespace MailAgent\Mail;

use ZBateson\MailMimeParser\Header\AddressHeader;
use ZBateson\MailMimeParser\Header\DateHeader;
use ZBateson\MailMimeParser\MailMimeParser;

/** Eine geparste Mail: Kopfdaten, lesbarer Text und PDF-Anhänge. */
final class Message
{
    /** @param list<array{name: string, bytes: string}> $pdfs */
    public function __construct(
        public readonly string $messageId,
        public readonly string $subject,
        public readonly string $fromEmail,
        public readonly string $fromName,
        public readonly ?\DateTimeImmutable $date,
        public readonly string $text,
        public readonly array $pdfs,
    ) {
    }

    private static ?MailMimeParser $parser = null;

    public static function parse(string $raw, bool $withPdfs = true): self
    {
        self::$parser ??= new MailMimeParser();
        $msg = self::$parser->parse($raw, false);

        $from = $msg->getHeader('From');
        [$email, $name] = ['', ''];
        if ($from instanceof AddressHeader) {
            $email = mb_strtolower((string) $from->getEmail());
            $name = (string) $from->getPersonName();
        }
        $date = null;
        $dh = $msg->getHeader('Date');
        if ($dh instanceof DateHeader && null !== $dh->getDateTime()) {
            $date = \DateTimeImmutable::createFromInterface($dh->getDateTime());
        }

        $text = (string) $msg->getTextContent();
        $html = (string) $msg->getHtmlContent();
        // Kurzer Textteil oder Warenkorb-Tabelle (PayPal): HTML ist dann aussagekräftiger
        if ('' !== $html && (mb_strlen(trim($text)) < 200 || str_contains($html, 'cartDetails'))) {
            $text = self::htmlToText($html);
        }

        $pdfs = [];
        if ($withPdfs) {
            foreach ($msg->getAllAttachmentParts() as $part) {
                $type = mb_strtolower((string) $part->getContentType());
                $file = (string) $part->getFilename();
                if ('application/pdf' !== $type && !str_ends_with(mb_strtolower($file), '.pdf')) {
                    continue;
                }
                $bytes = (string) $part->getContent();
                if (str_starts_with($bytes, '%PDF-') && \strlen($bytes) <= 8 * 1024 * 1024) {
                    $pdfs[] = ['name' => '' !== $file ? $file : 'Rechnung.pdf', 'bytes' => $bytes];
                }
                if (\count($pdfs) >= 3) {
                    break;
                }
            }
        }

        $fix = static fn (string $v): string => mb_scrub($v, 'UTF-8');

        return new self(
            messageId: trim((string) $msg->getHeaderValue('Message-ID'), '<> '),
            subject: $fix(trim((string) $msg->getHeaderValue('Subject'))),
            fromEmail: $email,
            fromName: $fix($name),
            date: $date,
            text: $fix(self::clean($text)),
            pdfs: $pdfs,
        );
    }

    public static function htmlToText(string $html): string
    {
        $html = (string) preg_replace('#<(script|style|head)\b[^>]*>.*?</\1>#is', ' ', $html);
        // Zeilenumbrüche zwischen Tags entfernen, damit Tabellenzeilen auf einer Zeile bleiben
        $html = (string) preg_replace('#>\s*\n\s*<#', '><', $html);
        $html = (string) preg_replace('#<br\s*/?>|</(p|div|tr|li|h\d|table)>#i', "\n", $html);
        $html = (string) preg_replace('#</t[dh]>#i', "\t", $html);

        return html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    private static function clean(string $text): string
    {
        $text = str_replace(["\r\n", "\r", "\u{00A0}"], ["\n", "\n", ' '], $text);
        // Tabs bleiben als Spaltentrenner erhalten (Tabellenzeilen aus HTML)
        $text = (string) preg_replace('/ *\t[ \t]*/u', "\t", $text);
        $text = (string) preg_replace('/ {2,}/u', ' ', $text);
        $text = (string) preg_replace('/\n\s*\n+/u', "\n\n", $text);

        return trim($text);
    }

    /** Absender als "Name <mail>" */
    public function sender(): string
    {
        return '' !== $this->fromName ? $this->fromName.' <'.$this->fromEmail.'>' : $this->fromEmail;
    }
}
