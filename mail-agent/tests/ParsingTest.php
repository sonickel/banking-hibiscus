<?php

declare(strict_types=1);

namespace MailAgent\Tests;

use MailAgent\Extract\Hints;
use MailAgent\Mail\AmountExtractor;
use MailAgent\Mail\Message;
use MailAgent\Match\Matcher;
use MailAgent\Thunderbird\MboxReader;
use MailAgent\Thunderbird\ProfileFinder;
use PHPUnit\Framework\TestCase;

final class ParsingTest extends TestCase
{
    public function testAmounts(): void
    {
        $text = "Summe: 1.234,56 €\nEUR 43,64\n€12.34 und 7.50 EUR\nArtikelnr. 4711, Datum 12.04.2026, Version 1.2, 3,5 Sterne";
        self::assertSame([123456, 4364, 1234, 750], AmountExtractor::cents($text));
        self::assertSame(',4364,99,', AmountExtractor::encode([4364, 99]));
        self::assertSame('', AmountExtractor::encode([]));
    }

    public function testMboxSkipsExpungedAndKeepsOffsets(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'mbox');
        $a = "From - Mon Apr 13 09:30:00 2026\nX-Mozilla-Status: 0001\nSubject: A\n\nFrom here on\n\n";
        $b = "From - Mon Apr 13 09:31:00 2026\nX-Mozilla-Status: 0009\nSubject: B\n\nweg\n\n";
        $c = "From - Mon Apr 13 09:32:00 2026\nSubject: C\n\nText\n";
        file_put_contents($file, $a.$b.$c);
        $msgs = iterator_to_array(MboxReader::messages($file), false);
        self::assertCount(2, $msgs);
        self::assertStringContainsString('Subject: A', $msgs[0]['raw']);
        self::assertStringContainsString('From here on', $msgs[0]['raw']);
        self::assertSame(\strlen($a.$b), $msgs[1]['offset']);
        self::assertStringStartsWith('Subject: C', MboxReader::readAt($file, $msgs[1]['offset'], $msgs[1]['length']));
        // ab einer Position weiterlesen (neue Mails)
        self::assertCount(1, iterator_to_array(MboxReader::messages($file, \strlen($a.$b)), false));
        unlink($file);
    }

    public function testProfileFromIni(): void
    {
        $base = sys_get_temp_dir().'/tb'.bin2hex(random_bytes(4));
        mkdir($base.'/abc.default-release', 0o777, true);
        mkdir($base.'/old.default', 0o777, true);
        $ini = "[Profile1]\nName=old\nIsRelative=1\nPath=old.default\nDefault=1\n\n[Profile0]\nName=new\nIsRelative=1\nPath=abc.default-release\n\n[Install4F96D1932A9F858E]\nDefault=abc.default-release\n";
        self::assertSame($base.'/abc.default-release', ProfileFinder::fromIni($base, $ini));
        self::assertSame($base.'/old.default', ProfileFinder::fromIni($base, "[Profile1]\nPath=old.default\nDefault=1\n"));
    }

    private static function message(string $from, string $subject, string $text): Message
    {
        return Message::parse("From: $from\r\nSubject: $subject\r\nDate: Mon, 13 Apr 2026 09:30:00 +0200\r\nMessage-ID: <x@y>\r\nContent-Type: text/plain; charset=utf-8\r\n\r\n$text");
    }

    public function testAmazonHints(): void
    {
        $m = self::message('"Amazon.de" <bestellbestaetigung@amazon.de>', 'Bestellt: "Bosch Akku-Bohrschrauber 18V" und 1 weiterer Artikel',
            "Bestellnr. 302-1234567-7654321\nBosch Akku-Bohrschrauber 18V EUR 99,90\n2 x Bit-Set 32-teilig 10,40 €\nVersand EUR 0,00\nGesamtbetrag EUR 120,70\nZahlung mit Visa");
        $h = Hints::from($m, ['amazon.de' => 'Amazon.de']);
        self::assertSame('Amazon.de', $h['merchant']);
        self::assertSame('302-1234567-7654321', $h['order_no']);
        self::assertSame('order', $h['kind']);
        self::assertSame('https://www.amazon.de/gp/your-account/order-details?orderID=302-1234567-7654321', $h['url']);
        self::assertSame([['name' => 'Bosch Akku-Bohrschrauber 18V', 'qty' => 1, 'price' => 99.9], ['name' => 'Bit-Set 32-teilig', 'qty' => 2, 'price' => 10.4]], $h['items']);
        self::assertSame('Visa', $h['payment_method']);
    }

    public function testAmazonSubjectWithGermanQuotesStaysValidUtf8(): void
    {
        $m = self::message('bestellbestaetigung@amazon.de', 'Bestellt: „BROTECT Anti-Spy Schutzfolie…“', 'Bestellnr. 302-1234567-7654321');
        $h = Hints::from($m, []);
        self::assertSame('BROTECT Anti-Spy Schutzfolie', $h['items'][0]['name']);
        self::assertTrue(mb_check_encoding($h['items'][0]['name'], 'UTF-8'));
        self::assertNotFalse(json_encode($h, JSON_THROW_ON_ERROR));
    }

    public function testAmazonSubjectMehrArtikel(): void
    {
        $m = self::message('bestellbestaetigung@amazon.de', 'Bestellt: „Levi\'s Herren 559™ Relaxed...“ und 1 mehr Artikel', 'Bestellnr. 028-5435318-8702704');
        self::assertSame("Levi's Herren 559™ Relaxed", Hints::from($m, [])['items'][0]['name']);
    }

    public function testPaypalHints(): void
    {
        $m = self::message('service@paypal.de', 'Ihr Zahlungsbeleg für Microsoft Payments', "Sie haben eine Zahlung an Microsoft Payments gesendet.\nTransaktionscode: 7XK12345AB678901C\nBetrag: 119,44 €");
        $h = Hints::from($m, ['paypal.de' => 'PayPal']);
        self::assertSame('Microsoft Payments', $h['merchant']);
        self::assertSame('payment', $h['kind']);
        self::assertSame('PayPal', $h['payment_method']);
        self::assertSame('7XK12345AB678901C', $h['invoice_no']);
    }

    public function testInvoiceNumberAndKind(): void
    {
        $m = self::message('rechnung@stadtwerke.example', 'Ihre Rechnung', 'Rechnungsnummer: 2026/04-1234 vom 13.04.2026');
        $h = Hints::from($m, []);
        self::assertSame('2026/04-1234', $h['invoice_no']);
        self::assertSame('invoice', $h['kind']);
        self::assertSame('subscription', Hints::kind('Verlängerung Ihres Abos'));
    }

    public function testScore(): void
    {
        $amazon = ['date' => '2026-04-15', 'name' => 'Amazon EU S.a r.l.', 'purpose' => '302-1234567-7654321 Amazon.de Bestellung'];
        $mail = ['date' => '2026-04-12 09:30:00', 'sender' => 'Amazon.de <bestellbestaetigung@amazon.de>', 'subject' => 'Bestellt: Bohrschrauber', 'hint' => 1, 'has_pdf' => 0];
        self::assertSame(90, Matcher::score($amazon, $mail, ['amazon.de' => 'Amazon.de']));

        // gleicher Betrag in einem Newsletter: zu wenig Punkte
        $news = ['date' => '2026-04-10 07:00:00', 'sender' => 'Shop <news@shop.example>', 'subject' => 'Angebote der Woche', 'hint' => 0, 'has_pdf' => 0];
        self::assertLessThan(Matcher::MIN_SCORE, Matcher::score($amazon, $news));

        $paypal = ['date' => '2026-04-02', 'name' => 'PayPal Europe S.a.r.l. et Cie S.C.A', 'purpose' => '1054728217273/PP.8090.PP/. Microsoft Payments, Ihr Einkauf bei Microsoft'];
        self::assertSame('Microsoft', Matcher::paypalMerchant($paypal['purpose']));
        $pp = ['date' => '2026-04-01 18:00:00', 'sender' => 'service@paypal.de', 'subject' => 'Ihr Zahlungsbeleg für Microsoft Payments', 'hint' => 1, 'has_pdf' => 0];
        self::assertGreaterThanOrEqual(80, Matcher::score($paypal, $pp, ['paypal.de' => 'PayPal']));
        self::assertNotContains('gmbh', Matcher::tokens('Stadtwerke Würzburg GmbH'));
    }

    public function testPaypalHtmlCart(): void
    {
        $row = static fn (string $n, string $p) => "<tr>\n  <td><span><span>$n</span></span></td>\n  <td><span>$p\u{00A0}€\u{00A0}EUR</span></td>\n  <td><span>1</span></td>\n  <td><span>$p\u{00A0}€\u{00A0}EUR</span></td>\n</tr>\n";
        $html = '<html><head><style>p{}</style></head><body><table id="cartDetails"><tr><td><strong>Zahlung an</strong><br/><span>Stern &amp; Schatz GmbH</span><br /><span>info@example.org</span></td>'
            ."\n<td><strong>Mitteilung an Zahlungsempfänger</strong></td></tr>\n<tr><td><strong>Transaktionscode</strong><br/><span>9BR5284514001084D</span></td></tr></table>\n"
            .'<table id="cartDetails"><tr><th>Beschreibung</th><th>Einzelpreis</th><th>Menge</th><th>Betrag</th></tr>'."\n"
            .$row('Binary Tree - T-Shirt (Fair Geekwear) / XL / Blau', '22,95').$row('.exe ausführen - T-Shirt / XL / Dunkelrot', '21,95')
            ."<tr><td><span>Versand und Verpackung</span></td>\n<td><span>5,99\u{00A0}€\u{00A0}EUR</span></td></tr></table></body></html>";
        $raw = "From: service@paypal.de\r\nSubject: Beleg für Ihre Zahlung an Stern & Schatz GmbH\r\nDate: Thu, 23 Apr 2026 09:30:00 +0200\r\nMessage-ID: <p@y>\r\nContent-Type: text/html; charset=utf-8\r\n\r\n$html";
        $h = Hints::from(Message::parse($raw), []);
        self::assertSame('Stern & Schatz GmbH', $h['merchant']);
        self::assertSame('9BR5284514001084D', $h['invoice_no']);
        self::assertCount(2, $h['items']);
        self::assertSame('.exe ausführen - T-Shirt / XL / Dunkelrot', $h['items'][1]['name']);
        self::assertSame(21.95, $h['items'][1]['price']);
    }

    public function testAmazonTextItems(): void
    {
        $text = "Bestellnr.\n306-2917997-4398706\n\n* AUVON Tablettenbox 7 Tage Morgens Mittags Abends Nachts, Medikamentenbox\n  Menge: 1\n  8.46 EUR\n\n* Automatisch Desinfektionsspender, Dalugo 400ml Seifenspender\n  Menge: 2\n  14.44 EUR\n\nSumme\n37.34 EUR";
        $items = Hints::amazonItems($text);
        self::assertCount(2, $items);
        self::assertSame(2, $items[1]['qty']);
        self::assertSame(14.44, $items[1]['price']);
        self::assertStringStartsWith('AUVON Tablettenbox', $items[0]['name']);
    }
}
