<?php

declare(strict_types=1);

namespace App\Receipt;

/**
 * Import der Amazon-Bestellhistorie ("Meine Daten anfordern" → Ihre Bestellungen → Order History.csv).
 * Eine Zeile je Artikel. Amazon bucht je Sendung ab, deshalb wird nach Bestellung + Versanddatum gruppiert
 * und die Sendung (sonst die ganze Bestellung) über Betrag und Datum einer Amazon-Buchung zugeordnet.
 * Ohne KI, nur App-Schema.
 */
final class AmazonImport
{
    /** Spalten (klein geschrieben) und mögliche Namen in der Datei */
    private const COLUMNS = [
        'order_id' => ['order id', 'bestellnummer'],
        'order_date' => ['order date', 'bestelldatum'],
        'ship_date' => ['ship date', 'versanddatum'],
        'product' => ['product name', 'produktname', 'artikel'],
        'quantity' => ['quantity', 'menge', 'anzahl'],
        'unit_price' => ['unit price', 'einzelpreis', 'stückpreis'],
        'total' => ['total owed', 'gesamtbetrag', 'betrag'],
        'currency' => ['currency', 'währung'],
        'status' => ['order status', 'bestellstatus'],
        'payment' => ['payment instrument type', 'zahlungsart'],
        'website' => ['website'],
    ];
    public const MAX_BYTES = 20 * 1024 * 1024;

    /**
     * @return list<array{order_id: string, order_date: string, ship_date: ?string, total: float, currency: string, payment: ?string, website: string, items: list<array{name: string, qty: int, price: ?float}>}>
     *
     * @throws \InvalidArgumentException wenn die Datei keine Amazon-Bestellhistorie ist
     */
    public static function parse(string $csv): array
    {
        $csv = preg_replace('/^\xEF\xBB\xBF/', '', $csv) ?? $csv;
        $fh = fopen('php://memory', 'r+');
        fwrite($fh, $csv);
        rewind($fh);
        $firstLine = (string) fgets($fh);
        $sep = substr_count($firstLine, ';') > substr_count($firstLine, ',') ? ';' : ',';
        rewind($fh);

        $header = fgetcsv($fh, null, $sep, '"', '');
        if (!\is_array($header)) {
            throw new \InvalidArgumentException('Datei ist leer');
        }
        $idx = [];
        foreach ($header as $i => $name) {
            $name = mb_strtolower(trim((string) $name));
            foreach (self::COLUMNS as $key => $names) {
                if (!isset($idx[$key]) && \in_array($name, $names, true)) {
                    $idx[$key] = $i;
                }
            }
        }
        foreach (['order_id', 'order_date', 'product', 'total'] as $required) {
            if (!isset($idx[$required])) {
                throw new \InvalidArgumentException('Das ist keine Amazon-Bestellhistorie (Spalte „'.self::COLUMNS[$required][0].'“ fehlt).');
            }
        }

        $groups = [];
        $rows = 0;
        while (false !== ($row = fgetcsv($fh, null, $sep, '"', ''))) {
            if (++$rows > 50000) {
                break;
            }
            $get = static fn (string $k): string => isset($idx[$k]) ? trim((string) ($row[$idx[$k]] ?? '')) : '';
            $orderId = $get('order_id');
            $orderDate = self::date($get('order_date'));
            $total = self::number($get('total'));
            if ('' === $orderId || null === $orderDate || null === $total || preg_match('/cancel|storniert/i', $get('status'))) {
                continue;
            }
            $shipDate = self::date($get('ship_date'));
            $key = $orderId.'|'.($shipDate ?? '');
            $groups[$key] ??= ['order_id' => mb_substr($orderId, 0, 60), 'order_date' => $orderDate, 'ship_date' => $shipDate, 'total' => 0.0,
                'currency' => preg_match('/^[A-Z]{3}$/', $get('currency')) ? $get('currency') : 'EUR',
                'payment' => '' !== $get('payment') && 'Not Available' !== $get('payment') ? mb_substr($get('payment'), 0, 30) : null,
                'website' => $get('website'), 'items' => []];
            $groups[$key]['total'] += $total;
            $qty = max(1, (int) self::number($get('quantity')));
            $name = mb_substr($get('product'), 0, 200);
            if ('' !== $name && \count($groups[$key]['items']) < 100) {
                $groups[$key]['items'][] = ['name' => $name, 'qty' => $qty, 'price' => self::number($get('unit_price')) ?? round($total / $qty, 2)];
            }
        }
        fclose($fh);

        return array_values(array_map(static function (array $g) {
            $g['total'] = round($g['total'], 2);

            return $g;
        }, array_filter($groups, static fn (array $g) => $g['total'] > 0)));
    }

    /**
     * Ordnet Sendungen Buchungen zu: gleicher Betrag, Buchung 2 Tage vor bis 14 Tage nach Versand
     * (ohne Versanddatum: bis 30 Tage nach Bestellung). Steht die Bestellnummer im Verwendungszweck, reicht das.
     * Mehrere Sendungen ohne eigene Buchung werden als ganze Bestellung versucht.
     *
     * @param list<array<string, mixed>>                                                     $shipments aus parse()
     * @param list<array{id: int, datum: string, betrag: float, empfaenger_name: ?string, zweck_full: string}> $bookings  offene Ausgaben
     *
     * @return array{matches: list<array{shipment: array<string, mixed>, booking_id: int, confidence: int}>, unmatched: int}
     */
    public static function match(array $shipments, array $bookings): array
    {
        $byCents = [];
        foreach ($bookings as $b) {
            if ($b['betrag'] < 0) {
                $byCents[(int) round(-$b['betrag'] * 100)][] = $b;
            }
        }
        $used = [];
        $matches = [];
        $leftByOrder = [];

        $find = static function (array $s, float $total) use (&$byCents, &$used): ?array {
            $ref = new \DateTimeImmutable($s['ship_date'] ?? $s['order_date']);
            [$from, $to] = null !== $s['ship_date'] ? [$ref->modify('-2 days'), $ref->modify('+14 days')] : [$ref, $ref->modify('+30 days')];
            $best = null;
            foreach ($byCents[(int) round($total * 100)] ?? [] as $b) {
                if (isset($used[$b['id']])) {
                    continue;
                }
                $text = mb_strtolower(($b['empfaenger_name'] ?? '').' '.$b['zweck_full']);
                $hasOrder = str_contains($b['zweck_full'], $s['order_id']);
                $isAmazon = $hasOrder || str_contains($text, 'amazon') || str_contains($text, 'amzn');
                $d = new \DateTimeImmutable($b['datum']);
                if (!$isAmazon || (!$hasOrder && ($d < $from || $d > $to))) {
                    continue;
                }
                $distance = abs($d->getTimestamp() - $ref->getTimestamp());
                $score = $hasOrder ? 100 : 90;
                if (null === $best || $score > $best[1] || $score === $best[1] && $distance < $best[2]) {
                    $best = [$b, $score, $distance];
                }
            }

            return null === $best ? null : ['booking' => $best[0], 'confidence' => $best[1]];
        };

        foreach ($shipments as $s) {
            $hit = $find($s, $s['total']);
            if (null !== $hit) {
                $used[$hit['booking']['id']] = true;
                $matches[] = ['shipment' => $s, 'booking_id' => $hit['booking']['id'], 'confidence' => $hit['confidence']];
            } else {
                $leftByOrder[$s['order_id']][] = $s;
            }
        }

        // Ganze Bestellung in einer Abbuchung
        $unmatched = 0;
        foreach ($leftByOrder as $orderId => $parts) {
            if (\count($parts) < 2) {
                ++$unmatched;
                continue;
            }
            $whole = $parts[0];
            $whole['ship_date'] = max(array_map(static fn ($p) => $p['ship_date'] ?? $p['order_date'], $parts));
            $whole['total'] = round(array_sum(array_column($parts, 'total')), 2);
            $whole['items'] = array_merge(...array_column($parts, 'items'));
            $hit = $find($whole, $whole['total']);
            if (null === $hit) {
                $unmatched += \count($parts);
                continue;
            }
            $used[$hit['booking']['id']] = true;
            $matches[] = ['shipment' => $whole, 'booking_id' => $hit['booking']['id'], 'confidence' => $hit['confidence']];
        }

        return ['matches' => $matches, 'unmatched' => $unmatched];
    }

    /** @param array<string, mixed> $s @return array<string, mixed> Daten für ReceiptIngest */
    public static function toReceipt(array $s, int $bookingId, int $confidence): array
    {
        $tld = preg_match('/amazon\.(de|com|at|co\.uk|fr|it|es|nl)/i', (string) $s['website'], $m) ? strtolower($m[1]) : 'de';

        return [
            'mail_hash' => hash('sha256', 'amazon-csv:'.$s['order_id'].'|'.($s['ship_date'] ?? '')),
            'umsatz_id' => $bookingId,
            'kind' => 'order',
            'merchant' => 'Amazon.'.$tld,
            'order_no' => $s['order_id'],
            'doc_date' => $s['order_date'],
            'total' => $s['total'],
            'currency' => $s['currency'],
            'payment_method' => $s['payment'],
            'items' => $s['items'],
            'url' => 'https://www.amazon.'.$tld.'/gp/your-account/order-details?orderID='.rawurlencode($s['order_id']),
            'subject' => 'Amazon-Bestellung '.$s['order_id'].(null !== $s['ship_date'] ? ', versandt '.(new \DateTimeImmutable($s['ship_date']))->format('d.m.Y') : ''),
            'sender' => 'Amazon-Bestellhistorie (CSV)',
            'source' => 'import:amazon',
            'confidence' => $confidence,
        ];
    }

    private static function date(string $v): ?string
    {
        if ('' === $v || preg_match('/not available|nicht verfügbar/i', $v)) {
            return null;
        }
        if (preg_match('/^(\d{1,2})\.(\d{1,2})\.(\d{4})/', $v, $m)) {
            $v = \sprintf('%04d-%02d-%02d', $m[3], $m[2], $m[1]);
        }
        try {
            return (new \DateTimeImmutable($v))->setTimezone(new \DateTimeZone('Europe/Berlin'))->format('Y-m-d');
        } catch (\Exception) {
            return null;
        }
    }

    private static function number(string $v): ?float
    {
        $v = trim(str_replace(["\u{00A0}", '€', 'EUR', ' ', "'"], '', $v));
        if ('' === $v || !preg_match('/^-?[\d.,]+$/', $v)) {
            return null;
        }
        if (str_contains($v, ',') && (!str_contains($v, '.') || strrpos($v, ',') > strrpos($v, '.'))) {
            $v = str_replace(['.', ','], ['', '.'], $v); // 1.234,56
        } else {
            $v = str_replace(',', '', $v); // 1,234.56
        }

        return is_numeric($v) ? (float) $v : null;
    }
}
