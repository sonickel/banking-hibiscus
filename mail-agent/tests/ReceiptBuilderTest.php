<?php

declare(strict_types=1);

namespace MailAgent\Tests;

use MailAgent\Extract\OllamaExtractor;
use MailAgent\Extract\ReceiptBuilder;
use MailAgent\Mail\Message;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;

final class ReceiptBuilderTest extends TestCase
{
    private const BOOKING = ['id' => 7, 'date' => '2026-03-01', 'amount' => -12.99, 'name' => 'Spotify AB', 'purpose' => 'Spotify Premium'];

    private static function mail(): Message
    {
        return Message::parse("From: Spotify <no-reply@spotify.com>\r\nSubject: Deine Quittung\r\nDate: Sun, 1 Mar 2026 08:00:00 +0100\r\nMessage-ID: <q@spotify>\r\n\r\nPremium Individual 12,99 EUR\r\nGesamt 12,99 EUR\r\nNächste Zahlung am 01.04.2026");
    }

    /** @param array<string, mixed> $answer */
    private static function llm(array $answer, array &$requests = []): OllamaExtractor
    {
        $http = new MockHttpClient(static function (string $method, string $url, array $options) use ($answer, &$requests) {
            $requests[] = json_decode($options['body'], true);

            return new JsonMockResponse(['message' => ['content' => json_encode($answer)]]);
        });

        return new OllamaExtractor($http, 'http://127.0.0.1:11434', 'test-model', 30);
    }

    public function testWithoutAiUsesRulesAndBookingAmount(): void
    {
        $r = (new ReceiptBuilder(['spotify.com' => 'Spotify'], null))->build(self::BOOKING, self::mail(), str_repeat('a', 64), 80)['receipt'];
        self::assertSame('Spotify', $r['merchant']);
        self::assertSame('payment', $r['kind']);
        self::assertSame(12.99, $r['total']);
        self::assertSame(7, $r['umsatz_id']);
        self::assertSame(80, $r['confidence']);
    }

    public function testAiFillsItemsAndTerms(): void
    {
        $requests = [];
        $llm = self::llm(['relevant' => true, 'kind' => 'subscription', 'merchant' => 'Spotify AB', 'order_no' => null, 'invoice_no' => null, 'contract_no' => null,
            'doc_date' => '2026-03-01', 'total' => 12.99, 'payment_method' => 'Lastschrift', 'items' => [['name' => 'Premium Individual', 'qty' => 1, 'price' => 12.99]],
            'period_from' => '2026-03-01', 'period_to' => '2026-03-31', 'term' => '1 Monat', 'cancel_notice' => null], $requests);
        $r = (new ReceiptBuilder(['spotify.com' => 'Spotify'], $llm))->build(self::BOOKING, self::mail(), str_repeat('a', 64), 80)['receipt'];
        self::assertSame('subscription', $r['kind']);
        self::assertSame('Spotify', $r['merchant'], 'bekannter Händlername bleibt');
        self::assertSame([['name' => 'Premium Individual', 'qty' => 1, 'price' => 12.99]], $r['items']);
        self::assertSame('1 Monat', $r['term']);
        self::assertSame('2026-03-31', $r['period_to']);
        self::assertSame(90, $r['confidence']);
        self::assertSame('test-model', $requests[0]['model']);
        self::assertSame(0, $requests[0]['options']['temperature']);
        self::assertArrayHasKey('properties', $requests[0]['format']);
    }

    public function testInventedTotalLowersConfidence(): void
    {
        $llm = self::llm(['relevant' => true, 'kind' => 'other', 'merchant' => 'X', 'total' => 99.0, 'items' => []]);
        $r = (new ReceiptBuilder([], $llm))->build(self::BOOKING, self::mail(), str_repeat('a', 64), 80)['receipt'];
        self::assertSame(12.99, $r['total']);
        self::assertSame(70, $r['confidence']);
    }

    public function testNotRelevantIsDiscarded(): void
    {
        $llm = self::llm(['relevant' => false, 'kind' => 'other', 'merchant' => 'X', 'total' => null, 'items' => []]);
        $res = (new ReceiptBuilder([], $llm))->build(self::BOOKING, self::mail(), str_repeat('a', 64), 65);
        self::assertNull($res['receipt']);
    }
}
