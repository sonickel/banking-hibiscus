<?php

declare(strict_types=1);

namespace MailAgent\Api;

use Symfony\Contracts\HttpClient\HttpClientInterface;

/** Verbindung zur Banking-App: offene Buchungen holen, Belege und PDFs senden. */
final class ServerClient
{
    public function __construct(private readonly HttpClientInterface $http, private readonly string $url, private readonly string $token)
    {
        if ('' === $token) {
            throw new \RuntimeException('AGENT_TOKEN fehlt. Schlüssel in der Web-App unter Belege erzeugen und in .env.local eintragen.');
        }
    }

    /** @return array<string, mixed> */
    public function ping(): array
    {
        return $this->request('GET', '/api/agent/ping')->toArray();
    }

    /** @return list<array{id: int, date: string, amount: float, name: string, iban: string, purpose: string, skip_mails: list<string>}> */
    public function bookings(\DateTimeImmutable $since, bool $refresh = false): array
    {
        $query = ['since' => $since->format('Y-m-d')] + ($refresh ? ['refresh' => '1'] : []);

        return $this->request('GET', '/api/agent/bookings', ['query' => $query])->toArray()['bookings'] ?? [];
    }

    /** @param array<string, mixed> $receipt @return array{id: int, status: string} */
    public function sendReceipt(array $receipt): array
    {
        // Kaputte Zeichen aus Mails ersetzen statt abbrechen
        $body = json_encode($receipt, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);

        return $this->request('POST', '/api/agent/receipts', ['body' => $body, 'headers' => ['Content-Type' => 'application/json']])->toArray();
    }

    public function uploadPdf(string $mailHash, string $name, string $bytes): void
    {
        $this->request('PUT', '/api/agent/receipts/'.$mailHash.'/pdf', [
            'query' => ['name' => $name],
            'body' => $bytes,
            'headers' => ['Content-Type' => 'application/pdf'],
        ])->getContent();
    }

    /** @param array<string, mixed> $options */
    private function request(string $method, string $path, array $options = []): \Symfony\Contracts\HttpClient\ResponseInterface
    {
        $options['headers'] = ($options['headers'] ?? []) + ['Authorization' => 'Bearer '.$this->token, 'Accept' => 'application/json'];
        $options['timeout'] ??= 30;

        return $this->http->request($method, $this->url.$path, $options);
    }
}
