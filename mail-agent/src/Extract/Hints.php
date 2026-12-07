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
            $h['items'] = self::lineItems($m->text);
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
            if (preg_match('/(?:Zahlung an|bezahlt an|gesendet an|Sie haben eine Zahlung an|You sent a payment to|payment to)\s+(.{2,80}?)(?:\s+gesendet|\s+gesendet\.|\.|\n|$)/iu', $text, $x)) {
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
