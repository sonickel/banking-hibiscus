<?php

declare(strict_types=1);

namespace App\Controller;

use App\Sync\SyncSnapshot;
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

    #[Route('/bankzugang/abrufen', name: 'app_bank_access_sync', methods: ['POST'])]
    public function sync(Request $request, BankModeService $bankMode, SyncSnapshot $snapshot): Response
    {
        $this->assertCsrf($request, 'bank_access');
        $snapshot->take();
        $bankMode->requestSync();
        $this->addFlash('success', 'Abruf gestartet. Falls die Bank eine Freigabe verlangt, kommt gleich eine Push-Meldung aufs Handy. Neue Umsätze erscheinen nach ein bis drei Minuten.');

        return $this->redirectToRoute('app_dashboard');
    }

    /**
     * Wird vom Webserver (Caddy forward_auth) vor jedem Zugriff auf /vnc/* aufgerufen.
     * Nur von innen erreichbar; Caddy blockiert /_intern/* von außen.
     */
    #[Route('/_intern/vnc-auth', name: 'app_vnc_auth', methods: ['GET'])]
    public function vncAuth(BankModeService $bankMode): Response
    {
        if (!$this->isFullyLoggedIn()) {
            return new Response('', Response::HTTP_UNAUTHORIZED, ['Cache-Control' => 'no-store']);
        }
        if (!$bankMode->current()->isGui()) {
            return new Response('', Response::HTTP_FORBIDDEN, ['Cache-Control' => 'no-store']);
        }

        return new Response('', Response::HTTP_NO_CONTENT, ['Cache-Control' => 'no-store']);
    }

    /**
     * Prüf-Endpunkt für die Verwaltungsseiten des Payment Servers (/hibiscus/*), z. B. um die PIN
     * für den automatischen Abruf zu hinterlegen. Nur mit vollständigem Login (Passwort + 2FA).
     */
    #[Route('/_intern/admin-auth', name: 'app_admin_auth', methods: ['GET'])]
    public function adminAuth(): Response
    {
        $status = $this->isFullyLoggedIn() ? Response::HTTP_NO_CONTENT : Response::HTTP_UNAUTHORIZED;

        return new Response('', $status, ['Cache-Control' => 'no-store']);
    }

    private function isFullyLoggedIn(): bool
    {
        $user = $this->getUser();

        return $user instanceof User
            && $this->isGranted('IS_AUTHENTICATED_FULLY')
            && $this->isGranted('ROLE_USER')
            && $user->hasTotpEnabled();
    }

    private function assertCsrf(Request $request, string $id): void
    {
        if (!$this->isCsrfTokenValid($id, (string) $request->request->get('_csrf_token'))) {
            throw $this->createAccessDeniedException('Ungültiges Formular.');
        }
    }
}
