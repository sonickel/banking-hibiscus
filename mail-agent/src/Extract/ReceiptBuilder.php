<?php

declare(strict_types=1);

namespace MailAgent\Extract;

use MailAgent\Mail\AmountExtractor;
use MailAgent\Mail\Message;
use MailAgent\Mail\PdfText;

/**
 * Baut aus Buchung + Mail den Beleg für den Server: erst feste Regeln, dann (falls verfügbar) die lokale KI.
 * Die KI ergänzt nur; Bestellnummern aus den festen Regeln haben Vorrang, Beträge werden gegen die Mail geprüft.
 */
final class ReceiptBuilder
{
    /** @param array<string, string> $merchants */
    public function __construct(private readonly array $merchants, private readonly ?OllamaExtractor $llm)
    {
    }

    /**
     * @param array{id: int, date: string, amount: float, name: string, purpose: string} $booking
     *
     * @return array{receipt: ?array<string, mixed>, pdf: ?array{name: string, bytes: string}, reason: string}
     */
    public function build(array $booking, Message $m, string $mailHash, int $score): array
    {
        $pdf = self::pickPdf($m->pdfs);
        $pdfText = null !== $pdf ? PdfText::extract($pdf['bytes']) : '';
        $hints = Hints::from($m, $this->merchants, $pdfText);
        $cents = (int) round(abs($booking['amount']) * 100);
        $mailAmounts = AmountExtractor::cents($m->subject."\n".$m->text."\n".$pdfText);

        $r = [
            'mail_hash' => $mailHash,
            'umsatz_id' => $booking['id'],
            'kind' => $hints['kind'],
            'merchant' => $hints['merchant'] ?? self::fallbackMerchant($m),
            'order_no' => $hints['order_no'],
            'invoice_no' => $hints['invoice_no'],
            'contract_no' => null,
            'doc_date' => $m->date?->format('Y-m-d'),
            'total' => abs($booking['amount']),
            'currency' => 'EUR',
            'payment_method' => $hints['payment_method'],
            'items' => $hints['items'],
            'period_from' => null, 'period_to' => null, 'term' => null, 'cancel_notice' => null,
            'url' => $hints['url'],
            'subject' => $m->subject,
            'sender' => $m->sender(),
            'mail_date' => $m->date?->format(\DATE_ATOM),
            'source' => $hints['source'],
            'confidence' => $score,
        ];

        if (null !== $this->llm) {
            $ai = $this->llm->extract($m, $pdfText, $booking);
            if (null === $ai) {
                return ['receipt' => null, 'pdf' => null, 'reason' => 'KI hat nicht geantwortet'];
            }
            if (false === ($ai['relevant'] ?? true) && $score < 80) {
                return ['receipt' => null, 'pdf' => null, 'reason' => 'KI: kein Beleg zu dieser Buchung'];
            }
            $r['source'] = $hints['source'].'+'.$this->llm->model();
            $r['confidence'] = min(100, $score + (true === ($ai['relevant'] ?? null) ? 10 : -10));
            if (\in_array($ai['kind'] ?? null, ['order', 'invoice', 'subscription', 'payment', 'other'], true) && 'other' !== $ai['kind']) {
                $r['kind'] = $ai['kind'];
            }
            $aiMerchant = self::str($ai['merchant'] ?? null);
            if (null !== $aiMerchant && (null === $hints['merchant'] || 'parser:paypal' === $hints['source'])) {
                $r['merchant'] = $aiMerchant;
            }
            foreach (['order_no', 'invoice_no', 'contract_no', 'payment_method', 'term', 'cancel_notice'] as $k) {
                $r[$k] ??= self::str($ai[$k] ?? null);
            }
            foreach (['doc_date', 'period_from', 'period_to'] as $k) {
                $v = self::str($ai[$k] ?? null);
                if (null !== $v && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) {
                    $r[$k] = $v;
                }
            }
            // Gesamtbetrag der KI nur, wenn er wirklich in der Mail steht; sonst bleibt der Buchungsbetrag
            if (is_numeric($ai['total'] ?? null)) {
                $aiCents = (int) round(abs((float) $ai['total']) * 100);
                if (!\in_array($aiCents, $mailAmounts, true)) {
                    $r['confidence'] = max(0, $r['confidence'] - 20);
                } elseif ($aiCents !== $cents) {
                    $r['total'] = $aiCents / 100; // z. B. Teillieferung: Server legt dann nur einen Vorschlag an
                }
            }
            $items = [];
            foreach (\is_array($ai['items'] ?? null) ? \array_slice($ai['items'], 0, 30) : [] as $i) {
                $name = self::str($i['name'] ?? null);
                if (null === $name) {
                    continue;
                }
                $price = is_numeric($i['price'] ?? null) ? round((float) $i['price'], 2) : null;
                $items[] = ['name' => $name, 'qty' => max(1, (int) ($i['qty'] ?? 1)), 'price' => null !== $price && abs($price) < 1e6 ? $price : null];
            }
            if ([] !== $items) {
                $r['items'] = $items;
            }
        }

        return ['receipt' => $r, 'pdf' => $pdf, 'reason' => 'ok'];
    }

    /** @param list<array{name: string, bytes: string}> $pdfs */
    private static function pickPdf(array $pdfs): ?array
    {
        foreach ($pdfs as $p) {
            if (preg_match('/rechnung|invoice|beleg|quittung|receipt/i', $p['name'])) {
                return $p;
            }
        }

        return $pdfs[0] ?? null;
    }

    private static function fallbackMerchant(Message $m): string
    {
        if ('' !== $m->fromName) {
            return $m->fromName;
        }
        $domain = substr((string) strrchr($m->fromEmail, '@'), 1);

        return '' !== $domain ? $domain : 'Unbekannt';
    }

    private static function str(mixed $v): ?string
    {
        if (!\is_string($v)) {
            return null;
        }
        $v = trim($v);

        return '' === $v || 'null' === mb_strtolower($v) ? null : $v;
    }
}
