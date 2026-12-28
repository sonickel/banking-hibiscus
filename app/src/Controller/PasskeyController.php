<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\User;
use App\Security\PocketId;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Eigenes Konto mit Pocket ID verknüpfen, damit die Anmeldung mit Passkey klappt. */
#[IsGranted('ROLE_USER')]
final class PasskeyController extends AbstractController
{
    #[Route('/sicherheit/passkey', name: 'app_passkey', methods: ['GET'])]
    public function index(PocketId $pocketId): Response
    {
        return $this->render('security/passkey.html.twig', ['enabled' => $pocketId->isEnabled(), 'linked' => null !== $this->user()->getOidcSubject()]);
    }

    /**
     * Bewusst ein Link (GET) mit Prüfwert statt eines Formulars: Die Content-Security-Policy erlaubt
     * Formularen keine Weiterleitung auf die fremde Adresse von Pocket ID.
     */
    #[Route('/sicherheit/passkey/verknuepfen', name: 'app_passkey_link', methods: ['GET'])]
    public function link(Request $request, PocketId $pocketId): Response
    {
        if (!$pocketId->isEnabled()) {
            throw $this->createNotFoundException();
        }
        if (!$this->isCsrfTokenValid('passkey_link', $request->query->getString('token'))) {
            throw $this->createAccessDeniedException('Ungültiger Link.');
        }
        $pocketId->beginLink($request->getSession(), $this->user());

        return $this->redirectToRoute('_oidc_login_start_main');
    }

    #[Route('/sicherheit/passkey/trennen', name: 'app_passkey_unlink', methods: ['POST'])]
    public function unlink(Request $request, EntityManagerInterface $entityManager): Response
    {
        if (!$this->isCsrfTokenValid('passkey_unlink', (string) $request->request->get('_csrf_token'))) {
            throw $this->createAccessDeniedException('Ungültiges Formular.');
        }
        $this->user()->unlinkOidc();
        $entityManager->flush();
        $this->addFlash('success', 'Pocket ID ist nicht mehr verknüpft. Die Anmeldung geht jetzt nur noch mit Passwort und Code.');

        return $this->redirectToRoute('app_passkey');
    }

    private function user(): User
    {
        $user = $this->getUser();
        \assert($user instanceof User);

        return $user;
    }
}
