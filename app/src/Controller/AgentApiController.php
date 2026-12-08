<?php

declare(strict_types=1);

namespace App\Controller;

use App\Category\CategoryRepository;
use App\Category\DefaultCategories;
use App\Hibiscus\HibiscusReader;
use App\Receipt\ReceiptFiles;
use App\Receipt\ReceiptIngest;
use App\Receipt\ReceiptRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Schnittstelle für den Mail-Dienst auf dem PC (Anmeldung per Schlüssel, siehe AgentTokenAuthenticator).
 * Der Dienst sieht nur Buchungen ohne Beleg (Datum, Betrag, Empfänger, Zweck) und kann nur Belege anlegen.
 */
#[Route('/api/agent')]
final class AgentApiController extends AbstractController
{
    /** Buchungen dieser Kategorien haben keine Rechnung (Umbuchung, Kredit, Sparen, Bargeld, Gebühren) */
    private const NO_RECEIPT_CATEGORIES = [DefaultCategories::TRANSFER, DefaultCategories::LOAN_RATE, DefaultCategories::SAVING, 1102, 1103, 1201];
    private const MAX_JSON = 256 * 1024;

    public function __construct(
        private readonly HibiscusReader $hibiscus,
        private readonly ReceiptRepository $receipts,
        private readonly CategoryRepository $categories,
    ) {
    }

    #[Route('/ping', name: 'api_agent_ping', methods: ['GET'])]
    public function ping(): JsonResponse
    {
        return $this->json(['ok' => true, 'bank_data' => $this->hibiscus->isAvailable()]);
    }

    #[Route('/bookings', name: 'api_agent_bookings', methods: ['GET'])]
    public function bookings(Request $request): JsonResponse
    {
        $limit = new \DateTimeImmutable('first day of this month -26 months');
        $since = \DateTimeImmutable::createFromFormat('!Y-m-d', (string) $request->query->get('since', '')) ?: new \DateTimeImmutable('-24 months');
        if ($since < $limit) {
            $since = $limit;
        }
        // refresh=1: auch Buchungen mit Beleg, damit verbesserte Parser die Belege neu füllen
        $refresh = $request->query->getBoolean('refresh');
        $state = $this->receipts->bookingState();
        $assign = $this->categories->allAssignments();

        $out = [];
        foreach ($this->hibiscus->transactionsSince($since) as $tx) {
            $cat = $assign[$tx['id']]['category_id'] ?? null;
            if ($tx['betrag'] >= 0 || (!$refresh && isset($state['done'][$tx['id']])) || \in_array($cat, self::NO_RECEIPT_CATEGORIES, true)) {
                continue;
            }
            $out[] = [
                'id' => $tx['id'],
                'date' => $tx['datum'],
                'amount' => round($tx['betrag'], 2),
                'name' => (string) $tx['empfaenger_name'],
                'iban' => (string) $tx['empfaenger_konto'],
                'purpose' => $tx['zweck_full'],
                'skip_mails' => $state['rejected'][$tx['id']] ?? [],
            ];
        }

        return $this->json(['since' => $since->format('Y-m-d'), 'bookings' => $out]);
    }

    #[Route('/receipts', name: 'api_agent_receipt', methods: ['POST'])]
    public function receipt(Request $request, ReceiptIngest $ingest): JsonResponse
    {
        $body = $request->getContent();
        if (\strlen($body) > self::MAX_JSON) {
            return $this->json(['error' => 'zu groß'], Response::HTTP_REQUEST_ENTITY_TOO_LARGE);
        }
        try {
            $data = json_decode($body, true, 16, JSON_THROW_ON_ERROR);
            if (!\is_array($data)) {
                throw new \InvalidArgumentException('JSON-Objekt erwartet');
            }

            return $this->json($ingest->ingest($data));
        } catch (\JsonException|\InvalidArgumentException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
    }

    #[Route('/receipts/{hash}/pdf', name: 'api_agent_receipt_pdf', requirements: ['hash' => '[0-9a-f]{64}'], methods: ['PUT'])]
    public function pdf(string $hash, Request $request, ReceiptFiles $files): JsonResponse
    {
        $receipt = $this->receipts->findByMail($hash);
        if (null === $receipt) {
            return $this->json(['error' => 'Beleg unbekannt'], Response::HTTP_NOT_FOUND);
        }
        $bytes = $request->getContent();
        if (\strlen($bytes) > ReceiptFiles::MAX_BYTES || !ReceiptFiles::isPdf($bytes)) {
            return $this->json(['error' => 'keine PDF-Datei oder größer als 8 MB'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        $name = preg_replace('/[^\pL\pN ._()-]+/u', '_', (string) $request->query->get('name', 'Rechnung.pdf')) ?: 'Rechnung.pdf';
        $file = $files->store($bytes);
        $files->remove($receipt['pdf_file']);
        $this->receipts->update($receipt['id'], ['pdf_file' => $file, 'pdf_name' => mb_substr($name, 0, 120), 'pdf_size' => \strlen($bytes)]);

        return $this->json(['ok' => true]);
    }
}
