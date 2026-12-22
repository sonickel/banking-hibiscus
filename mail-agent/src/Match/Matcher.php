<?php

declare(strict_types=1);

namespace MailAgent\Match;

use MailAgent\Index\Store;

/**
 * Sucht zu einer Buchung passende Mails im Index: gleicher Betrag, passendes Zeitfenster, passender Absender.
 * Ergebnis ist eine Punktzahl (0–100); ab MIN_SCORE wird die Mail ausgewertet.
 */
final class Matcher
{
    public const MIN_SCORE = 55;

    /** Wörter aus Buchungstexten, die nichts über den Händler sagen */
    private const STOP = ['gmbh', 'europe', 'sarl', 's.a.r.l', 'scs', 'kgaa', 'ag', 'se', 'ltd', 'inc', 'cie', 'et', 'und', 'der', 'die', 'das',
        'ihr', 'ihre', 'einkauf', 'bei', 'bestellung', 'lastschrift', 'zahlung', 'payments', 'payment', 'kartenzahlung', 'sepa', 'basislastschrift',
        'mandat', 'referenz', 'kundennr', 'rechnung', 'vielen', 'dank', 'online', 'debit', 'visa', 'mastercard', 'google', 'pay', 'apple',
        'deutschland', 'germany', 'services', 'service', 'international', 'b.v', 'markt', 'shop', 'store', 'www', 'com', 'net'];

    /** @param array<string, string> $merchants Teil der Absenderadresse => Händlername */
    public function __construct(private readonly Store $store, private readonly array $merchants = [])
    {
    }

    /**
     * @param array{id: int, date: string, amount: float, name: string, purpose: string, skip_mails?: list<string>} $booking
     *
     * @return list<array{mail: array<string, mixed>, score: int}> beste zuerst, nur ab MIN_SCORE
     */
    public function find(array $booking): array
    {
        $cents = (int) round(abs($booking['amount']) * 100);
        $date = new \DateTimeImmutable($booking['date']);
        // Bestellung/Rechnung kommt meist vor der Abbuchung (Amazon bucht beim Versand, Lastschriften werden
        // angekündigt), seltener danach.
        $from = $date->modify('-45 days')->format('Y-m-d');
        $to = $date->modify('+10 days')->format('Y-m-d');
        $skip = array_flip($booking['skip_mails'] ?? []);
        $done = $this->store->evaluated($booking['id']);

        $out = [];
        foreach ($this->store->candidates($cents, $from, $to) as $mail) {
            if (isset($skip[$mail['mail_hash']]) || isset($done[$mail['mail_hash']]) || $this->store->isUsed($mail['mail_hash'])) {
                continue;
            }
            $score = self::score($booking, $mail, $this->merchants);
            if ($score >= self::MIN_SCORE) {
                $out[] = ['mail' => $mail, 'score' => $score];
            }
        }
        usort($out, static fn (array $a, array $b) => $b['score'] <=> $a['score']);

        return $out;
    }

    /**
     * @param array{date: string, name: string, purpose: string} $booking
     * @param array{date: string, sender: string, subject: string, hint: int|bool, has_pdf: int|bool} $mail
     * @param array<string, string> $merchants
     */
    public static function score(array $booking, array $mail, array $merchants = []): int
    {
        $score = 40; // Betrag stimmt genau
        $sender = mb_strtolower($mail['sender']);
        $subject = mb_strtolower($mail['subject']);
        $bookingText = mb_strtolower($booking['name'].' '.$booking['purpose']);

        // Händler aus der Buchung im Absender oder Betreff?
        $tokens = self::tokens($booking['name'].' '.self::paypalMerchant($booking['purpose']));
        $inSender = $inSubject = false;
        foreach ($tokens as $t) {
            $inSender = $inSender || str_contains($sender, $t);
            $inSubject = $inSubject || str_contains($subject, $t);
        }
        // Bekannter Händler: Absender-Domain passt zum Buchungstext (z. B. amazon.de ↔ "Amazon EU S.a r.l.")
        foreach ($merchants as $domain => $name) {
            if (str_contains($sender, $domain)) {
                $key = mb_strtolower(explode('.', $domain)[0]);
                if (str_contains($bookingText, $key) || str_contains($bookingText, 'amzn') && 'amazon' === $key) {
                    $inSender = true;
                }
            }
        }
        $score += $inSender ? 30 : ($inSubject ? 15 : 0);

        // Bestellnummer aus dem Verwendungszweck im Betreff (Amazon, eBay)
        if (preg_match('/\b(\d{3}-\d{7}-\d{7}|\d{2}-\d{5}-\d{5})\b/', $booking['purpose'], $m) && str_contains($mail['subject'], $m[1])) {
            $score += 30;
        }
        if ($mail['hint']) {
            $score += 10;
        }
        $days = abs((new \DateTimeImmutable(substr($mail['date'], 0, 10)))->diff(new \DateTimeImmutable($booking['date']))->days);
        $score += $days <= 7 ? 10 : ($days <= 21 ? 5 : 0);

        return min(100, $score);
    }

    /** PayPal-Buchungen: "… Ihr Einkauf bei Microsoft" → "Microsoft" */
    public static function paypalMerchant(string $purpose): string
    {
        return preg_match('/(?:Ihr Einkauf bei|Einkauf bei|purchase at)\s+(.+)$/iu', $purpose, $m) ? $m[1] : '';
    }

    /** @return list<string> aussagekräftige Wörter (klein, mind. 4 Zeichen) */
    public static function tokens(string $text): array
    {
        $words = preg_split('/[^\pL\pN]+/u', mb_strtolower($text), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_values(array_unique(array_filter($words, static fn (string $w) => mb_strlen($w) >= 4 && !ctype_digit($w) && !\in_array($w, self::STOP, true))));
    }
}
