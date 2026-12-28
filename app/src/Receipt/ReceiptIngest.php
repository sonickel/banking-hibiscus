<?php

declare(strict_types=1);

namespace App\Receipt;

use App\Category\CategoryRepository;
use App\Hibiscus\HibiscusReader;

/**
 * Nimmt ein Ergebnis des Mail-Dienstes an, prüft jedes Feld und entscheidet über die Verknüpfung.
 * Die Buchung wird hier noch einmal gegengeprüft: Nur wenn der Betrag stimmt und der Dienst sich sicher ist,
 * wird direkt verknüpft, sonst landet der Beleg als Vorschlag auf der Seite "Belege".
 */
final class ReceiptIngest
{
    public const KINDS = ['order' => 'Bestellung', 'invoice' => 'Rechnung', 'subscription' => 'Abo/Vertrag', 'payment' => 'Zahlung', 'other' => 'Beleg'];
    public const AUTO_LINK_CONFIDENCE = 70;

    public function __construct(
        private readonly ReceiptRepository $receipts,
        private readonly HibiscusReader $hibiscus,
        private readonly CategoryRepository $categories,
    ) {
    }

    /**
     * @param array<string, mixed> $in JSON des Mail-Dienstes
     *
     * @return array{id: int, status: string}
     *
     * @throws \InvalidArgumentException bei ungültigen Daten
     */
    public function ingest(array $in): array
    {
        $hash = (string) ($in['mail_hash'] ?? '');
        if (!preg_match('/^[0-9a-f]{64}$/', $hash)) {
            throw new \InvalidArgumentException('mail_hash muss ein SHA-256 (hex) sein');
        }
        $kind = (string) ($in['kind'] ?? 'other');
        if (!\array_key_exists($kind, self::KINDS)) {
            $kind = 'other';
        }
        $merchant = self::text($in['merchant'] ?? null, 120);
        if (null === $merchant) {
            throw new \InvalidArgumentException('merchant fehlt');
        }
        $total = self::amount($in['total'] ?? null);
        $items = self::items($in['items'] ?? []);
        $confidence = max(0, min(100, (int) ($in['confidence'] ?? 0)));
        $url = self::text($in['url'] ?? null, 255);
        if (null !== $url && !preg_match('#^https://[^\s<>"]+$#', $url)) {
            $url = null;
        }

        $data = [
            'mail_hash' => $hash,
            'kind' => $kind,
            'merchant' => $merchant,
            'order_no' => self::text($in['order_no'] ?? null, 60),
            'invoice_no' => self::text($in['invoice_no'] ?? null, 60),
            'contract_no' => self::text($in['contract_no'] ?? null, 60),
            'doc_date' => self::date($in['doc_date'] ?? null),
            'total' => null === $total ? null : number_format($total, 2, '.', ''),
            'currency' => preg_match('/^[A-Z]{3}$/', (string) ($in['currency'] ?? '')) ? (string) $in['currency'] : 'EUR',
            'payment_method' => self::text($in['payment_method'] ?? null, 30),
            'period_from' => self::date($in['period_from'] ?? null),
            'period_to' => self::date($in['period_to'] ?? null),
            'term' => self::text($in['term'] ?? null, 60),
            'cancel_notice' => self::text($in['cancel_notice'] ?? null, 60),
            'url' => $url,
            'subject' => self::text($in['subject'] ?? null, 200) ?? '',
            'sender' => self::text($in['sender'] ?? null, 120) ?? '',
            'mail_date' => self::dateTime($in['mail_date'] ?? null),
            'items' => (string) json_encode($items, JSON_UNESCAPED_UNICODE),
            'source' => self::text($in['source'] ?? null, 40) ?? 'unbekannt',
            'confidence' => $confidence,
        ];
        $data['search_text'] = mb_strtolower(implode(' ', array_filter([
            $merchant, $data['order_no'], $data['invoice_no'], $data['contract_no'], $data['subject'],
            ...array_map(static fn (array $i) => $i['name'], $items),
        ])));

        // Vorgeschlagene Buchung gegenprüfen
        $umsatzId = isset($in['umsatz_id']) && is_numeric($in['umsatz_id']) ? (int) $in['umsatz_id'] : null;
        $status = ReceiptRepository::SUGGESTED;
        if (null !== $umsatzId) {
            $tx = $this->hibiscus->transaction($umsatzId);
            if (null === $tx) {
                throw new \InvalidArgumentException('Buchung unbekannt');
            }
            $amountOk = null !== $total && abs(abs($total) - abs((float) $tx['betrag'])) < 0.005;
            if ($amountOk && $confidence >= self::AUTO_LINK_CONFIDENCE) {
                $status = ReceiptRepository::LINKED;
            }
        }
        $data['umsatz_id'] = $umsatzId;

        $existing = $this->receipts->findByMail($hash);
        if (null === $existing) {
            $id = $this->receipts->insert($data + ['status' => $status]);
            $this->applyCategory($umsatzId, $status, $items);

            return ['id' => $id, 'status' => $status];
        }
        // Eine Entscheidung des Benutzers (abgelehnt, bestätigt) bleibt bestehen, solange es um dieselbe Buchung geht.
        if ($existing['umsatz_id'] === $umsatzId && \in_array($existing['status'], [ReceiptRepository::REJECTED, ReceiptRepository::LINKED], true)) {
            $status = $existing['status'];
        }
        $this->receipts->update($existing['id'], $data + ['status' => $status]);
        $this->applyCategory($umsatzId, $status, $items);

        return ['id' => $existing['id'], 'status' => $status];
    }

    /**
     * Verknüpfter Beleg mit Artikeln: Kategorie aus den Artikeln (z. B. Kleidung statt Online-Shopping).
     * Von Hand gesetzte Kategorien bleiben.
     *
     * @param list<array{name: string, qty: int, price: ?float}> $items
     */
    public function applyCategory(?int $umsatzId, string $status, array $items): void
    {
        if (null === $umsatzId || ReceiptRepository::LINKED !== $status) {
            return;
        }
        $category = ItemCategorizer::categorize($items);
        if (null !== $category && $this->categories->exists($category)) {
            $this->categories->setFromReceipt($umsatzId, $category);
        }
    }

    private static function text(mixed $v, int $max): ?string
    {
        if (!\is_string($v) && !\is_int($v) && !\is_float($v)) {
            return null;
        }
        $v = trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', (string) $v));
        if ('' === $v || !mb_check_encoding($v, 'UTF-8')) {
            return null;
        }

        return mb_substr($v, 0, $max);
    }

    private static function amount(mixed $v): ?float
    {
        if (!is_numeric($v)) {
            return null;
        }
        $f = round((float) $v, 2);

        return abs($f) < 1e9 ? $f : null;
    }

    private static function date(mixed $v): ?string
    {
        if (!\is_string($v) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) {
            return null;
        }
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $v);

        return false !== $d && $d->format('Y-m-d') === $v ? $v : null;
    }

    private static function dateTime(mixed $v): ?string
    {
        if (!\is_string($v)) {
            return null;
        }
        try {
            return (new \DateTimeImmutable($v))->setTimezone(new \DateTimeZone('Europe/Berlin'))->format('Y-m-d H:i:s');
        } catch (\Exception) {
            return null;
        }
    }

    /** @return list<array{name: string, qty: int, price: ?float}> */
    private static function items(mixed $v): array
    {
        if (!\is_array($v)) {
            return [];
        }
        $out = [];
        foreach (\array_slice(array_values($v), 0, 100) as $item) {
            if (!\is_array($item) || null === ($name = self::text($item['name'] ?? null, 200))) {
                continue;
            }
            $qty = (int) ($item['qty'] ?? 1);
            $out[] = ['name' => $name, 'qty' => $qty >= 1 && $qty <= 999 ? $qty : 1, 'price' => self::amount($item['price'] ?? null)];
        }

        return $out;
    }
}
