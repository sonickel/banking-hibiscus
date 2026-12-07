<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Receipt\AmazonImport;
use PHPUnit\Framework\TestCase;

final class AmazonImportTest extends TestCase
{
    private const CSV = <<<'CSV'
        "Website","Order ID","Order Date","Currency","Unit Price","Total Owed","Quantity","Payment Instrument Type","Order Status","Ship Date","Product Name"
        "Amazon.de","302-1111111-1111111","2026-03-10T08:00:00Z","EUR","34.99","34.99","1","Visa - 1234","Closed","2026-03-11T10:00:00Z","Anker Ladegerät 65W"
        "Amazon.de","302-1111111-1111111","2026-03-10T08:00:00Z","EUR","4.35","8.70","2","Visa - 1234","Closed","2026-03-11T10:00:00Z","USB-C Kabel"
        "Amazon.de","302-2222222-2222222","2026-03-20T08:00:00Z","EUR","10.00","10.00","1","Visa - 1234","Closed","2026-03-21T10:00:00Z","Teil A"
        "Amazon.de","302-2222222-2222222","2026-03-20T08:00:00Z","EUR","5.00","5.00","1","Visa - 1234","Closed","2026-03-25T10:00:00Z","Teil B"
        "Amazon.de","302-3333333-3333333","2026-03-22T08:00:00Z","EUR","99.00","99.00","1","Visa - 1234","Cancelled","Not Available","Storniert"
        "Amazon.de","302-4444444-4444444","2026-03-23T08:00:00Z","EUR","12.00","12.00","1","Visa - 1234","Closed","2026-03-23T10:00:00Z","Ohne Buchung"
        CSV;

    public function testParseGroupsByShipment(): void
    {
        $s = AmazonImport::parse(self::CSV);
        self::assertCount(4, $s, 'storniert fällt weg, Bestellung 2 hat zwei Sendungen');
        self::assertSame('302-1111111-1111111', $s[0]['order_id']);
        self::assertSame(43.69, $s[0]['total']);
        self::assertSame('2026-03-11', $s[0]['ship_date']);
        self::assertSame([['name' => 'Anker Ladegerät 65W', 'qty' => 1, 'price' => 34.99], ['name' => 'USB-C Kabel', 'qty' => 2, 'price' => 4.35]], $s[0]['items']);
    }

    public function testGermanSemicolonFile(): void
    {
        $csv = "Bestellnummer;Bestelldatum;Produktname;Menge;Einzelpreis;Gesamtbetrag\n028-1;05.01.2026;Buch;1;12,90;12,90\n";
        $s = AmazonImport::parse($csv);
        self::assertSame(12.9, $s[0]['total']);
        self::assertSame('2026-01-05', $s[0]['order_date']);
        self::assertNull($s[0]['ship_date']);
    }

    public function testRejectsOtherFiles(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        AmazonImport::parse("Datum,Betrag\n2026-01-01,12\n");
    }

    public function testMatch(): void
    {
        $bookings = [
            ['id' => 1, 'datum' => '2026-03-12', 'betrag' => -43.69, 'empfaenger_name' => 'Amazon EU S.a r.l.', 'zweck_full' => 'AMZN Mktp DE'],
            ['id' => 2, 'datum' => '2026-03-27', 'betrag' => -15.00, 'empfaenger_name' => 'AMAZON PAYMENTS', 'zweck_full' => '302-2222222-2222222'],
            ['id' => 3, 'datum' => '2026-03-24', 'betrag' => -12.00, 'empfaenger_name' => 'REWE', 'zweck_full' => 'Einkauf'],
            ['id' => 4, 'datum' => '2026-06-01', 'betrag' => -43.69, 'empfaenger_name' => 'Amazon', 'zweck_full' => 'zu spät'],
        ];
        $r = AmazonImport::match(AmazonImport::parse(self::CSV), $bookings);
        $byBooking = array_column(array_map(static fn ($m) => [$m['booking_id'], $m], $r['matches']), 1, 0);
        self::assertSame([1, 2], array_keys($byBooking));
        self::assertSame(90, $byBooking[1]['confidence']);
        self::assertSame(15.0, $byBooking[2]['shipment']['total'], 'zwei Sendungen in einer Abbuchung');
        self::assertCount(2, $byBooking[2]['shipment']['items']);
        self::assertSame(1, $r['unmatched'], 'REWE mit gleichem Betrag zählt nicht');

        $receipt = AmazonImport::toReceipt($byBooking[1]['shipment'], 1, 90);
        self::assertSame('https://www.amazon.de/gp/your-account/order-details?orderID=302-1111111-1111111', $receipt['url']);
        self::assertSame('Visa - 1234', $receipt['payment_method']);
    }
}
