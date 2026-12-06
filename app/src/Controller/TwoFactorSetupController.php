<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\User;
use App\Security\SecretBox;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Doctrine\ORM\EntityManagerInterface;
use Scheb\TwoFactorBundle\Security\TwoFactor\Provider\Totp\TotpAuthenticatorInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Pflicht-Einrichtung der Zwei-Faktor-Anmeldung (TOTP-App wie Aegis, 2FAS, Google Authenticator). */
#[IsGranted('ROLE_USER')]
final class TwoFactorSetupController extends AbstractController
{
    private const SESSION_KEY = 'totp_setup_secret';

    #[Route('/sicherheit/zwei-faktor', name: 'app_2fa_setup', methods: ['GET', 'POST'])]
    public function setup(
        Request $request,
        TotpAuthenticatorInterface $totpAuthenticator,
        SecretBox $secretBox,
        EntityManagerInterface $entityManager,
    ): Response {
        $user = $this->getUser();
        \assert($user instanceof User);
        if ($user->hasTotpEnabled()) {
            return $this->redirectToRoute('app_dashboard');
        }

        $session = $request->getSession();
        $secret = $session->get(self::SESSION_KEY);
        if (!\is_string($secret) || '' === $secret) {
            $secret = $totpAuthenticator->generateSecret();
            $session->set(self::SESSION_KEY, $secret);
        }

        $error = null;
        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('totp_setup', (string) $request->request->get('_csrf_token'))) {
                $error = 'Das Formular ist abgelaufen. Bitte erneut versuchen.';
            } else {
                $code = (string) preg_replace('/\D/', '', (string) $request->request->get('code'));
                $candidate = new TotpCandidate($user->getUsername(), $secret);
                if ($totpAuthenticator->checkCode($candidate, $code)) {
                    $user->enableTotp($secret, $secretBox->encrypt($secret));
                    $entityManager->flush();
                    $session->remove(self::SESSION_KEY);
                    $session->migrate(true);
                    $this->addFlash('success', 'Zwei-Faktor-Anmeldung ist eingerichtet.');

                    return $this->redirectToRoute('app_dashboard');
                }
                $error = 'Der Code stimmt nicht. Bitte den aktuellen Code aus der App eingeben.';
            }
        }

        $uri = sprintf(
            'otpauth://totp/%s:%s?secret=%s&issuer=%s&algorithm=SHA1&digits=6&period=30',
            rawurlencode('Banking'),
            rawurlencode($user->getUsername()),
            $secret,
            rawurlencode('Banking'),
        );
        $qrSvg = (new Writer(new ImageRenderer(new RendererStyle(220, 1), new SvgImageBackEnd())))->writeString($uri);

        return $this->render('security/2fa_setup.html.twig', [
            'qr_svg' => $qrSvg,
            'secret' => trim(chunk_split($secret, 4, ' ')),
            'error' => $error,
        ], new Response(null, $error ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK));
    }
}
