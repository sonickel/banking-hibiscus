<?php

declare(strict_types=1);

namespace MailAgent;

use MailAgent\Api\ServerClient;
use MailAgent\Extract\ReceiptBuilder;
use MailAgent\Index\Store;
use MailAgent\Mail\Message;
use MailAgent\Match\Matcher;
use MailAgent\Thunderbird\MboxReader;

/** Ein Durchlauf: offene Buchungen holen, passende Mails suchen, auswerten, Ergebnis an den Server. */
final class Agent
{
    public function __construct(
        private readonly Store $store,
        private readonly Matcher $matcher,
        private readonly ReceiptBuilder $builder,
        private readonly ?ServerClient $server,
    ) {
    }

    /**
     * @param list<array{id: int, date: string, amount: float, name: string, purpose: string, skip_mails?: list<string>}> $bookings
     * @param callable(string): void $log
     *
     * @return array{bookings: int, candidates: int, sent: int, linked: int, discarded: int}
     */
    public function run(array $bookings, callable $log, bool $dryRun = false, ?int $limit = null): array
    {
        $stats = ['bookings' => \count($bookings), 'candidates' => 0, 'sent' => 0, 'linked' => 0, 'discarded' => 0];
        $evaluations = 0;
        foreach ($bookings as $b) {
            foreach ($this->matcher->find($b) as $c) {
                if (null !== $limit && $evaluations >= $limit) {
                    return $stats;
                }
                ++$evaluations;
                ++$stats['candidates'];
                $mail = $c['mail'];
                $label = \sprintf('%s %s € %s ⇐ „%s“ (%d Punkte)', $b['date'], number_format($b['amount'], 2, ',', '.'), $b['name'], $mail['subject'], $c['score']);
                try {
                    $raw = MboxReader::readAt($mail['folder'], (int) $mail['offset'], (int) $mail['length']);
                    $message = Message::parse($raw, true);
                } catch (\Throwable $e) {
                    $log('  übersprungen (Mail nicht lesbar): '.$label);
                    continue;
                }
                $result = $this->builder->build($b, $message, $mail['mail_hash'], $c['score']);
                if (null === $result['receipt']) {
                    ++$stats['discarded'];
                    $log('  verworfen ('.$result['reason'].'): '.$label);
                    if (!$dryRun && 'KI hat nicht geantwortet' !== $result['reason']) {
                        $this->store->remember($b['id'], $mail['mail_hash'], 'discarded', $result['reason']);
                    }
                    continue;
                }
                if ($dryRun || null === $this->server) {
                    $log('  Beleg: '.$label);
                    $log('    '.json_encode(array_diff_key($result['receipt'], array_flip(['mail_hash', 'subject', 'sender', 'mail_date'])), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
                    ++$stats['sent'];
                    break;
                }
                $answer = $this->server->sendReceipt($result['receipt']);
                if (null !== $result['pdf']) {
                    try {
                        $this->server->uploadPdf($mail['mail_hash'], $result['pdf']['name'], $result['pdf']['bytes']);
                    } catch (\Throwable $e) {
                        $log('    PDF nicht übertragen: '.$e->getMessage());
                    }
                }
                $this->store->remember($b['id'], $mail['mail_hash'], 'sent', $answer['status'] ?? null);
                ++$stats['sent'];
                if ('linked' === ($answer['status'] ?? '')) {
                    ++$stats['linked'];
                }
                $log(('linked' === ($answer['status'] ?? '') ? '  verknüpft: ' : '  Vorschlag: ').$label);
                break; // eine Mail je Buchung
            }
        }

        return $stats;
    }
}
