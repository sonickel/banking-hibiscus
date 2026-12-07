<?php

declare(strict_types=1);

namespace MailAgent\Extract;

use MailAgent\Mail\Message;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Lässt das lokale Modell (Ollama) die Mail auswerten. Antwort in einem festen JSON-Schema (structured outputs),
 * Temperatur 0. Nichts verlässt den PC.
 */
final class OllamaExtractor
{
    private const SCHEMA = [
        'type' => 'object',
        'properties' => [
            'relevant' => ['type' => 'boolean'],
            'kind' => ['type' => 'string', 'enum' => ['order', 'invoice', 'subscription', 'payment', 'other']],
            'merchant' => ['type' => 'string'],
            'order_no' => ['type' => ['string', 'null']],
            'invoice_no' => ['type' => ['string', 'null']],
            'contract_no' => ['type' => ['string', 'null']],
            'doc_date' => ['type' => ['string', 'null']],
            'total' => ['type' => ['number', 'null']],
            'payment_method' => ['type' => ['string', 'null']],
            'items' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => [
                'name' => ['type' => 'string'], 'qty' => ['type' => 'integer'], 'price' => ['type' => ['number', 'null']],
            ], 'required' => ['name', 'qty', 'price']]],
            'period_from' => ['type' => ['string', 'null']],
            'period_to' => ['type' => ['string', 'null']],
            'term' => ['type' => ['string', 'null']],
            'cancel_notice' => ['type' => ['string', 'null']],
        ],
        'required' => ['relevant', 'kind', 'merchant', 'order_no', 'invoice_no', 'contract_no', 'doc_date', 'total', 'payment_method', 'items',
            'period_from', 'period_to', 'term', 'cancel_notice'],
    ];

    private const PROMPT = <<<'TXT'
        Du wertest eine E-Mail aus, die zu einer Kontobuchung gehören könnte. Antworte nur mit JSON nach dem Schema.
        Regeln:
        - relevant: true nur, wenn die Mail eine Rechnung, Bestellung, Zahlungsbestätigung oder ein Vertrag/Abo ist und der Betrag der Buchung darin vorkommt.
        - kind: order (Bestellung), invoice (Rechnung), subscription (Abo, Vertrag, Versicherung, Mitgliedschaft), payment (Zahlungsbeleg), other.
        - merchant: der eigentliche Händler oder Anbieter (bei PayPal der Empfänger der Zahlung), kurz, ohne Rechtsform.
        - items: gekaufte Artikel oder Leistungen mit Menge und Einzelpreis in Euro (Zahl mit Punkt), höchstens 30. Keine Versandkosten als Artikel, außer es gibt sonst nichts.
        - Datumsangaben als JJJJ-MM-TT. total = Gesamtbetrag in Euro.
        - term (Laufzeit) und cancel_notice (Kündigungsfrist) nur, wenn ausdrücklich genannt, sonst null.
        - Erfinde nichts: Was nicht in der Mail steht, ist null.
        TXT;

    public function __construct(
        private readonly HttpClientInterface $http,
        private readonly string $url,
        private readonly string $model,
        private readonly int $timeout,
    ) {
    }

    public function available(): bool
    {
        try {
            $tags = $this->http->request('GET', $this->url.'/api/tags', ['timeout' => 5])->toArray();
        } catch (\Throwable) {
            return false;
        }
        foreach ($tags['models'] ?? [] as $m) {
            if (($m['name'] ?? '') === $this->model || ($m['model'] ?? '') === $this->model || ($m['name'] ?? '') === $this->model.':latest') {
                return true;
            }
        }

        return false;
    }

    public function model(): string
    {
        return $this->model;
    }

    /**
     * @param array{date: string, amount: float, name: string, purpose: string} $booking
     *
     * @return array<string, mixed>|null
     */
    public function extract(Message $m, string $pdfText, array $booking): ?array
    {
        $mail = "Betreff: {$m->subject}\nAbsender: {$m->sender()}\nDatum: ".($m->date?->format('Y-m-d') ?? '?')."\n\n".mb_substr($m->text, 0, 7000);
        if ('' !== $pdfText) {
            $mail .= "\n\n--- PDF-Anhang ---\n".mb_substr($pdfText, 0, 5000);
        }
        $context = sprintf("Buchung: %s, %s €, Empfänger: %s, Zweck: %s", $booking['date'], number_format(abs($booking['amount']), 2, ',', '.'),
            $booking['name'], mb_substr($booking['purpose'], 0, 200));

        try {
            $res = $this->http->request('POST', $this->url.'/api/chat', [
                'timeout' => $this->timeout,
                'max_duration' => $this->timeout,
                'headers' => ['Content-Type' => 'application/json'],
                'body' => json_encode([
                    'model' => $this->model,
                    'stream' => false,
                    'format' => self::SCHEMA,
                    'options' => ['temperature' => 0, 'num_ctx' => 8192],
                    // Denkmodus (Qwen3/3.5 u. a.) aus: schneller, und die Antwort ist direkt das JSON
                    ...(preg_match('/qwen3|deepseek-r1|gpt-oss|magistral/i', $this->model) ? ['think' => false] : []),
                    'messages' => [
                        ['role' => 'system', 'content' => self::PROMPT],
                        ['role' => 'user', 'content' => $context."\n\nE-Mail:\n".$mail],
                    ],
                ], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR),
            ])->toArray();
        } catch (\Throwable) {
            return null;
        }
        $data = json_decode((string) ($res['message']['content'] ?? ''), true);

        return \is_array($data) ? $data : null;
    }
}
