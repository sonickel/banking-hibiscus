<?php

declare(strict_types=1);

namespace App\Controller;

use App\Category\Categorizer;
use App\Category\CategoryRepository;
use App\Hibiscus\HibiscusReader;
use App\Receipt\AgentTokenRepository;
use App\Receipt\ReceiptFiles;
use App\Receipt\ReceiptIngest;
use App\Receipt\ReceiptRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\Routing\Attribute\Route;

/** Belege aus Mails: Vorschläge prüfen, verknüpfte Belege ansehen, Schlüssel für den Mail-Dienst verwalten. */
final class ReceiptController extends AbstractController
{
    public function __construct(private readonly ReceiptRepository $receipts)
    {
    }

    #[Route('/belege', name: 'app_receipts', methods: ['GET'])]
    public function index(HibiscusReader $hibiscus, AgentTokenRepository $tokens): Response
    {
        $suggested = $this->receipts->byStatus(ReceiptRepository::SUGGESTED);
        $linked = $this->receipts->byStatus(ReceiptRepository::LINKED, 100);
        $tx = [];
        if ($hibiscus->isAvailable()) {
            foreach (array_unique(array_filter(array_column([...$suggested, ...$linked], 'umsatz_id'))) as $id) {
                $tx[$id] = $hibiscus->transaction((int) $id);
            }
        }

        return $this->render('receipts/index.html.twig', [
            'suggested' => $suggested,
            'linked' => $linked,
            'tx' => $tx,
            'counts' => $this->receipts->counts(),
            'tokens' => $tokens->all(),
            'kinds' => ReceiptIngest::KINDS,
        ]);
    }

    #[Route('/belege/{id}/{action}', name: 'app_receipt_action', requirements: ['id' => '\d{1,10}', 'action' => 'bestaetigen|ablehnen'], methods: ['POST'])]
    public function action(int $id, string $action, Request $request, ReceiptIngest $ingest, CategoryRepository $categories, Categorizer $categorizer): Response
    {
        $receipt = $this->receipts->find($id);
        if (null === $receipt) {
            throw $this->createNotFoundException();
        }
        if ($this->isCsrfTokenValid('receipt'.$id, (string) $request->request->get('_csrf_token'))) {
            if ('bestaetigen' === $action && null !== $receipt['umsatz_id']) {
                $this->receipts->setStatus($id, ReceiptRepository::LINKED);
                $ingest->applyCategory($receipt['umsatz_id'], ReceiptRepository::LINKED, $receipt['items']);
                $this->addFlash('success', 'Beleg verknüpft.');
            } elseif ('ablehnen' === $action) {
                // bleibt gespeichert, damit der Mail-Dienst dieselbe Mail nicht wieder vorschlägt
                $this->receipts->setStatus($id, ReceiptRepository::REJECTED);
                if (null !== $receipt['umsatz_id'] && [] === array_filter($this->receipts->forTransaction($receipt['umsatz_id']), static fn (array $r) => ReceiptRepository::LINKED === $r['status'])) {
                    // Kategorie aus dem Beleg zurücknehmen, dann gelten wieder die Regeln
                    $categories->setFromReceipt($receipt['umsatz_id'], null);
                    $categorizer->run(true);
                }
                $this->addFlash('success', 'Verknüpfung entfernt.');
            }
        } else {
            $this->addFlash('error', 'Sitzung abgelaufen. Bitte noch einmal versuchen.');
        }

        if ('tx' === $request->request->get('back') && null !== $receipt['umsatz_id']) {
            return $this->redirectToRoute('app_transaction_detail', ['id' => $receipt['umsatz_id']]);
        }

        return $this->redirectToRoute('app_receipts');
    }

    #[Route('/belege/{id}/pdf', name: 'app_receipt_pdf', requirements: ['id' => '\d{1,10}'], methods: ['GET'])]
    public function pdf(int $id, ReceiptFiles $files, Request $request): Response
    {
        $receipt = $this->receipts->find($id);
        $path = null !== $receipt && null !== $receipt['pdf_file'] ? $files->path($receipt['pdf_file']) : null;
        if (null === $path) {
            throw $this->createNotFoundException();
        }
        $response = new BinaryFileResponse($path, 200, ['Content-Type' => 'application/pdf', 'Cache-Control' => 'no-store, private']);
        $name = (string) ($receipt['pdf_name'] ?: 'Rechnung.pdf');
        $response->setContentDisposition($request->query->getBoolean('download') ? ResponseHeaderBag::DISPOSITION_ATTACHMENT : ResponseHeaderBag::DISPOSITION_INLINE, $name, 'Rechnung.pdf');

        return $response;
    }

    #[Route('/belege/schluessel', name: 'app_receipt_token_create', methods: ['POST'])]
    public function createToken(Request $request, AgentTokenRepository $tokens): Response
    {
        if (!$this->isCsrfTokenValid('agent-token', (string) $request->request->get('_csrf_token'))) {
            $this->addFlash('error', 'Sitzung abgelaufen. Bitte noch einmal versuchen.');

            return $this->redirectToRoute('app_receipts');
        }
        $name = trim((string) $request->request->get('name', '')) ?: 'Mail-Dienst';
        $token = $tokens->create($name);

        // Einmalig anzeigen; gespeichert wird nur der Hash
        return $this->render('receipts/token.html.twig', ['token' => $token, 'name' => $name], new Response(headers: ['Cache-Control' => 'no-store, private']));
    }

    #[Route('/belege/schluessel/{id}/widerrufen', name: 'app_receipt_token_revoke', requirements: ['id' => '\d{1,10}'], methods: ['POST'])]
    public function revokeToken(int $id, Request $request, AgentTokenRepository $tokens): Response
    {
        if ($this->isCsrfTokenValid('agent-token-'.$id, (string) $request->request->get('_csrf_token'))) {
            $tokens->revoke($id);
            $this->addFlash('success', 'Schlüssel widerrufen.');
        }

        return $this->redirectToRoute('app_receipts');
    }
}
