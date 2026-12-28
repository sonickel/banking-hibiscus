<?php

declare(strict_types=1);

namespace App\Controller;

use App\Security\PocketId;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Authentication\AuthenticationUtils;

final class SecurityController extends AbstractController
{
    #[Route('/login', name: 'app_login', methods: ['GET', 'POST'])]
    public function login(AuthenticationUtils $authenticationUtils, PocketId $pocketId): Response
    {
        if ($this->getUser()) {
            // Verknüpfen mit Pocket ID fehlgeschlagen, die Anmeldung mit Passwort besteht weiter
            if (null !== $authenticationUtils->getLastAuthenticationError()) {
                $this->addFlash('error', 'Das Verknüpfen mit Pocket ID hat nicht geklappt. Bitte erneut versuchen.');

                return $this->redirectToRoute('app_passkey');
            }

            return $this->redirectToRoute('app_dashboard');
        }

        return $this->render('security/login.html.twig', [
            'last_username' => $authenticationUtils->getLastUsername(),
            'error' => $authenticationUtils->getLastAuthenticationError(),
            'passkey_enabled' => $pocketId->isEnabled(),
        ]);
    }

    #[Route('/logout', name: 'app_logout', methods: ['GET'])]
    public function logout(): never
    {
        throw new \LogicException('Wird von der Firewall abgefangen.');
    }
}
