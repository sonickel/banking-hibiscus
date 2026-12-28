<?php

declare(strict_types=1);

namespace MailAgent\Extract;

use MailAgent\Mail\Message;

/**
 * Feste Regeln ohne KI: Händler, Bestell- und Rechnungsnummer, Art und Zahlungsart.
 * Für Amazon, eBay und PayPal reichen sie allein für einen brauchbaren Beleg.
 */
final class Hints
{
    public const AMAZON_ORDER = '/\b(\d{3}-\d{7}-\d{7})\b/';
    public const EBAY_ORDER = '/\b(\d{2}-\d{5}-\d{5})\b/';

    /**
     * @param array<string, string> $merchants Teil der Absenderadresse => Name
     *
     * @return array{source: string, merchant: ?string, kind: string, order_no: ?string, invoice_no: ?string, url: ?string, payment_method: ?string, items: list<array{name: string, qty: int, price: ?float}>}
     */
    public static function from(Message $m, array $merchants, string $pdfText = ''): array
    {
        $text = $m->subject."\n".$m->text."\n".$pdfText;
        $h = ['source' => 'regeln', 'merchant' => null, 'kind' => self::kind($m->subject), 'order_no' => null, 'invoice_no' => null,
            'url' => null, 'payment_method' => null, 'items' => []];

        foreach ($merchants as $domain => $name) {
            if (str_contains($m->fromEmail, $domain)) {
                $h['merchant'] = $name;
                break;
            }
        }

        if (str_contains($m->fromEmail, 'amazon.')) {
            $h['source'] = 'parser:amazon';
            if (preg_match(self::AMAZON_ORDER, $text, $x)) {
                $h['order_no'] = $x[1];
                $tld = preg_match('/amazon\.(de|com|at|co\.uk|fr|it|es|nl)\b/', $m->fromEmail, $d) ? $d[1] : 'de';
                $h['url'] = 'https://www.amazon.'.$tld.'/gp/your-account/order-details?orderID='.$x[1];
                $h['kind'] = 'invoice' === $h['kind'] ? 'invoice' : 'order';
            }
            $h['items'] = self::amazonItems($m->text) ?: self::lineItems($m->text);
            // Betreff: Bestellt: „Produkt …“ und 2 weitere Artikel
            if ([] === $h['items'] && preg_match('/(?:Bestellt|Versandt|Zugestellt|Ordered|Shipped)\s*:\s*["„“»]?(.+?)["“”«]?(?:\s+und\s+\d+\s+(?:weitere?r?|mehr)\s+Artikel|\s+and\s+\d+\s+more\s+items?)?$/iu', $m->subject, $x)) {
                $h['items'][] = ['name' => (string) preg_replace('/^[\s"„“”»«]+|[\s"„“”»«….]+$/u', '', $x[1]), 'qty' => 1, 'price' => null];
            }
        } elseif (str_contains($m->fromEmail, 'ebay.')) {
            $h['source'] = 'parser:ebay';
            if (preg_match(self::EBAY_ORDER, $text, $x)) {
                $h['order_no'] = $x[1];
                $h['kind'] = 'order';
            }
        } elseif (str_contains($m->fromEmail, 'paypal.')) {
            $h['source'] = 'parser:paypal';
            $h['payment_method'] = 'PayPal';
            $h['kind'] = 'payment';
            $h['items'] = self::lineItems($m->text);
            if (preg_match('/(?:Zahlung an(?!\s+Empf)|bezahlt an|gesendet an|Sie haben eine Zahlung an|You sent a payment to|payment to)\s+(.{2,80}?)(?:\s+gesendet|\s+gesendet\.|\.|\n|$)/iu', $text, $x)) {
                $h['merchant'] = trim($x[1], " \t:,");
            } elseif (preg_match('/Händler\s*\n?\s*(.{2,80})/u', $text, $x)) {
                $h['merchant'] = trim($x[1]);
            }
            if (preg_match('/Transaktionscode\s*:?\s*([A-Z0-9]{12,20})/u', $text, $x)) {
                $h['invoice_no'] = $x[1];
            }
        }

        if (null === $h['invoice_no'] && preg_match('/(?:Rechnungs-?\s?(?:nummer|nr\.?)|Rechnung\s+Nr\.?|Invoice\s+(?:number|no\.?|#))\s*:?\s*([A-Z0-9][A-Z0-9\-\/]{3,30})/iu', $text, $x)) {
            $h['invoice_no'] = $x[1];
        }
        if (null === $h['payment_method']) {
            foreach (['Google Pay', 'Apple Pay', 'PayPal', 'Lastschrift', 'Kreditkarte', 'Visa', 'Mastercard'] as $pm) {
                if (false !== mb_stripos($text, $pm)) {
                    $h['payment_method'] = $pm;
                    break;
                }
            }
        }

        return $h;
    }

    /**
     * Artikelzeilen wie "Bosch Akku-Bohrschrauber 18V    EUR 99,90" (Summen, Versand und Steuer ausgenommen).
     *
     * @return list<array{name: string, qty: int, price: ?float}>
     */
    public static function lineItems(string $text): array
    {
        $items = [];
        foreach (preg_split('/\n/u', $text) ?: [] as $line) {
            // Tabellenzeile "Name<TAB>Einzelpreis<TAB>Menge<TAB>Betrag" (PayPal-Warenkorb u. ä.)
            $cells = array_values(array_filter(array_map(static fn (string $c) => trim($c, " \t\u{00A0}"), explode("\t", $line)), static fn (string $c) => '' !== $c));
            if (\count($cells) >= 4 && preg_match('/\pL/u', $cells[0]) && preg_match('/^\d{1,3}$/', $cells[2]) && null !== self::money($cells[3]) && null !== self::money($cells[1])) {
                if (!preg_match('/gesamt|summe|versand|verpackung|rabatt|gutschein/iu', $cells[0])) {
                    $items[] = ['name' => mb_substr($cells[0], 0, 150), 'qty' => (int) $cells[2], 'price' => self::money($cells[1])];
                }
                continue;
            }
            if (!preg_match('/^\s*(?:(\d{1,3})\s*[x×]\s+)?(\pL.{2,150}?)\s+(?:EUR\s?|€\s?)?(\d{1,5}(?:\.\d{3})*,\d{2})\s*(?:€|EUR)?\s*$/u', $line, $x)) {
                continue;
            }
            if (preg_match('/gesamt|summe|versand|verpackung|mwst|ust\.|steuer|rabatt|gutschein|zahlungs|betrag|total|shipping|subtotal|tax/iu', $x[2])) {
                continue;
            }
            $items[] = ['name' => trim($x[2], " \t:"), 'qty' => '' !== $x[1] ? (int) $x[1] : 1, 'price' => (float) str_replace(['.', ','], ['', '.'], $x[3])];
            if (\count($items) >= 30) {
                break;
            }
        }

        return $items;
    }

    /**
     * Amazon-Bestellmail (Textteil): "* Artikelname\n  Menge: 2\n  14.44 EUR" (Preis je Stück).
     *
     * @return list<array{name: string, qty: int, price: ?float}>
     */
    public static function amazonItems(string $text): array
    {
        $items = [];
        if (preg_match_all('/^\s*\*\s+(\S.{2,400}?)\s*\n\s*Menge:\s*(\d{1,3})\s*\n\s*(?:EUR\s?|€\s?)?(\d{1,5}(?:[.,]\d{3})*[.,]\d{2})\s*(?:EUR|€)?\s*$/mu', $text, $m, PREG_SET_ORDER)) {
            foreach (\array_slice($m, 0, 30) as $x) {
                $num = preg_replace('/[.,](?=\d{3}\b)/', '', $x[3]);
                $name = (string) preg_replace('/\s+/u', ' ', $x[1]);
                $items[] = ['name' => mb_strlen($name) > 150 ? rtrim(mb_substr($name, 0, 149)).'…' : $name, 'qty' => (int) $x[2], 'price' => (float) str_replace(',', '.', (string) $num)];
            }
        }

        return $items;
    }

    private static function money(string $cell): ?float
    {
        return preg_match('/^(?:EUR|€)?\s*(\d{1,5}(?:\.\d{3})*,\d{2})\s*(?:€\s*)?(?:EUR)?$/u', $cell, $x) ? (float) str_replace(['.', ','], ['', '.'], $x[1]) : null;
    }

    public static function kind(string $subject): string
    {
        $s = mb_strtolower($subject);

        return match (true) {
            (bool) preg_match('/rechnung|invoice/u', $s) => 'invoice',
            (bool) preg_match('/abo\b|abonnement|vertrag|mitglied|beitrag|verlängerung|subscription|renewal/u', $s) => 'subscription',
            (bool) preg_match('/bestell|order|bestellt|versandt/u', $s) => 'order',
            (bool) preg_match('/zahlung|payment|quittung|receipt|beleg/u', $s) => 'payment',
            default => 'other',
        };
    }
}
