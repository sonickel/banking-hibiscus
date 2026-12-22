<?php

declare(strict_types=1);

namespace MailAgent\Index;

use MailAgent\Config;
use MailAgent\Mail\AmountExtractor;
use MailAgent\Mail\Message;
use MailAgent\Mail\PdfText;
use MailAgent\Thunderbird\FolderScanner;
use MailAgent\Thunderbird\MboxReader;

/**
 * Baut den Index ohne KI: je Mail Absender, Datum, Betreff und alle Beträge aus Text und PDF-Anhang.
 * Liest nur neue Teile der Ordner; Thunderbird wird nie verändert.
 */
final class Indexer
{
    private readonly \DateTimeImmutable $since;

    public function __construct(private readonly Store $store, private readonly Config $config)
    {
        $this->since = new \DateTimeImmutable('first day of this month -'.($config->monthsBack + 1).' months');
    }

    /**
     * @param callable(string): void|null $progress
     *
     * @return array{folders: int, read: int, added: int, removed: int}
     */
    public function run(string $profile, ?callable $progress = null): array
    {
        $folders = (new FolderScanner($this->config->list('skip_folders')))->folders($profile);
        $stats = ['folders' => \count($folders), 'read' => 0, 'added' => 0, 'removed' => 0];
        // Ordner, die es nicht mehr gibt oder die jetzt übersprungen werden, aus dem Index nehmen
        $stats['removed'] = $this->store->forgetFoldersExcept(array_column($folders, 'path'));
        foreach ($folders as $f) {
            $progress && $progress($f['label']);
            $r = 'maildir' === $f['type'] ? $this->maildir($f['path']) : $this->mbox($f['path']);
            $stats['read'] += $r[0];
            $stats['added'] += $r[1];
        }

        return $stats;
    }

    /** @return array{0: int, 1: int} gelesen, aufgenommen */
    private function mbox(string $path): array
    {
        clearstatcache(true, $path);
        $size = (int) filesize($path);
        $known = $this->store->folder($path);
        $start = 0;
        if (null !== $known) {
            if ($size === $known['size'] && $known['scanned_to'] >= $size) {
                return [0, 0];
            }
            if ($size < $known['scanned_to']) {
                $this->store->forgetFolder($path); // Thunderbird hat den Ordner komprimiert: neu einlesen
            } else {
                $start = $known['scanned_to'];
            }
        }
        [$read, $added] = [0, 0];
        $pdo = $this->store->pdo();
        $pdo->beginTransaction();
        try {
            foreach (MboxReader::messages($path, $start) as $m) {
                if ($m['offset'] + $m['length'] > $size) {
                    break; // wird gerade geschrieben; beim nächsten Lauf
                }
                ++$read;
                $added += (int) $this->add($path, $m['offset'], $m['length'], $m['raw']);
                if (0 === $read % 500) {
                    $pdo->commit();
                    $pdo->beginTransaction();
                }
            }
            $this->store->setFolder($path, $size, $size);
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }

        return [$read, $added];
    }

    /** @return array{0: int, 1: int} */
    private function maildir(string $dir): array
    {
        [$read, $added] = [0, 0];
        foreach (['cur', 'new'] as $sub) {
            foreach (glob($dir.'/'.$sub.'/*') ?: [] as $file) {
                if (!is_file($file) || $this->store->hasMailAt($file, 0)) {
                    continue;
                }
                $size = (int) filesize($file);
                if ($size > MboxReader::MAX_MESSAGE || str_contains(basename($file), ':2,') && str_contains(substr(basename($file), (int) strpos(basename($file), ':2,')), 'T')) {
                    continue; // zu groß oder in Thunderbird gelöscht (Flag T)
                }
                ++$read;
                $added += (int) $this->add($file, 0, $size, (string) file_get_contents($file));
            }
        }

        return [$read, $added];
    }

    private function add(string $folder, int $offset, int $length, string $raw): bool
    {
        try {
            $head = Message::parse($raw, false);
        } catch (\Throwable) {
            return false;
        }
        if (null === $head->date || $head->date < $this->since) {
            return false;
        }
        foreach ($this->config->list('skip_senders') as $s) {
            if ('' !== $s && str_contains($head->fromEmail, $s)) {
                return false;
            }
        }
        $hint = $this->looksLikeReceipt($head);
        $text = $head->text;
        $hasPdf = false;
        if ($hint && preg_match('/application\/pdf|\.pdf/i', $raw)) {
            $full = Message::parse($raw, true);
            foreach ($full->pdfs as $pdf) {
                $hasPdf = true;
                $text .= "\n".PdfText::extract($pdf['bytes']);
            }
        }
        $amounts = AmountExtractor::cents($head->subject."\n".$text);
        $this->store->addMail([
            'folder' => $folder,
            'offset' => $offset,
            'length' => $length,
            'mail_hash' => self::hash($head, $folder, $offset),
            'date' => $head->date->setTimezone(new \DateTimeZone('Europe/Berlin'))->format('Y-m-d H:i:s'),
            'sender' => mb_substr($head->sender(), 0, 200),
            'subject' => mb_substr($head->subject, 0, 300),
            'amounts' => AmountExtractor::encode($amounts),
            'has_pdf' => $hasPdf,
            'hint' => $hint,
        ]);

        return true;
    }

    private function looksLikeReceipt(Message $m): bool
    {
        $hay = mb_strtolower($m->subject.' '.$m->fromEmail.' '.mb_substr($m->text, 0, 600));
        foreach ([...$this->config->list('receipt_words'), ...array_keys($this->config->merchants())] as $w) {
            if ('' !== $w && str_contains($hay, $w)) {
                return true;
            }
        }

        return false;
    }

    /** Gleiche Mail in mehreren Ordnern/Konten (Gmail "Alle Nachrichten", Umzug) = gleicher Hash. */
    public static function hash(Message $m, string $folder, int $offset): string
    {
        $id = mb_strtolower($m->messageId);

        return hash('sha256', '' !== $id ? 'mid:'.$id : 'loc:'.$folder.'#'.$offset);
    }
}
