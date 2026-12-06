<?php

declare(strict_types=1);

namespace App\Controller;

use App\BankMode\BankModeService;
use App\Entity\User;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * "Bankzugang freigeben": stoppt den Hibiscus-Server und zeigt Hibiscus mit Fenster im Browser
 * (noVNC), damit Einrichtung und TAN-Freigabe nur an einer Stelle passieren.
 */
final class BankAccessController extends AbstractController
{
    #[Route('/bankzugang', name: 'app_bank_access', methods: ['GET'])]
    public function index(BankModeService $bankMode): Response
    {
        return $this->render('bank_access/index.html.twig', ['mode' => $bankMode->current()]);
    }

    #[Route('/bankzugang/status', name: 'app_bank_access_status', methods: ['GET'])]
    public function status(BankModeService $bankMode): JsonResponse
    {
        $mode = $bankMode->current();

        return new JsonResponse(['mode' => $mode->mode, 'guiEndsAt' => $mode->guiEndsAt()?->format(\DATE_ATOM)], headers: ['Cache-Control' => 'no-store']);
    }

    #[Route('/bankzugang/oeffnen', name: 'app_bank_access_open', methods: ['POST'])]
    public function open(Request $request, BankModeService $bankMode): Response
    {
        $this->assertCsrf($request, 'bank_access');
        $bankMode->requestGui();
        $this->addFlash('info', 'Hibiscus wird mit Fenster gestartet. Das dauert etwa 20 Sekunden.');

        return $this->redirectToRoute('app_bank_access');
    }

    #[Route('/bankzugang/beenden', name: 'app_bank_access_close', methods: ['POST'])]
    public function close(Request $request, BankModeService $bankMode): Response
    {
        $this->assertCsrf($request, 'bank_access');
        $bankMode->requestServer();
        $this->addFlash('success', 'Hibiscus läuft gleich wieder im Hintergrund und ruft die Umsätze selbst ab.');

        return $this->redirectToRoute('app_bank_access');
    }

    /**
     * Wird vom Webserver (Caddy forward_auth) vor jedem Zugriff auf /vnc/* aufgerufen.
     * Nur von innen erreichbar; Caddy blockiert /_intern/* von außen.
     */
    #[Route('/_intern/vnc-auth', name: 'app_vnc_auth', methods: ['GET'])]
    public function vncAuth(BankModeService $bankMode): Response
    {
        $user = $this->getUser();
        if (!$user instanceof User || !$this->isGranted('IS_AUTHENTICATED_FULLY') || !$this->isGranted('ROLE_USER') || !$user->hasTotpEnabled()) {
            return new Response('', Response::HTTP_UNAUTHORIZED, ['Cache-Control' => 'no-store']);
        }
        if (!$bankMode->current()->isGui()) {
            return new Response('', Response::HTTP_FORBIDDEN, ['Cache-Control' => 'no-store']);
        }

        return new Response('', Response::HTTP_NO_CONTENT, ['Cache-Control' => 'no-store']);
    }

    private function assertCsrf(Request $request, string $id): void
    {
        if (!$this->isCsrfTokenValid($id, (string) $request->request->get('_csrf_token'))) {
            throw $this->createAccessDeniedException('Ungültiges Formular.');
        }
    }
}
