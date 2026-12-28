<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use App\Security\PocketId;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/** Schaltet die Pocket-ID-Adressen ab, wenn nichts eingerichtet ist, und fängt Ausfälle von Pocket ID ab. */
final class PocketIdSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private readonly PocketId $pocketId,
        private readonly UrlGeneratorInterface $urls,
        private readonly LoggerInterface $logger,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            // vor der Firewall (Priorität 8)
            KernelEvents::REQUEST => ['onRequest', 24],
            KernelEvents::EXCEPTION => ['onException', 16],
        ];
    }

    public function onRequest(RequestEvent $event): void
    {
        if ($event->isMainRequest() && !$this->pocketId->isEnabled() && $this->isOidcPath($event->getRequest()->getPathInfo())) {
            $event->setResponse(new Response('', Response::HTTP_NOT_FOUND));
        }
    }

    public function onException(ExceptionEvent $event): void
    {
        $request = $event->getRequest();
        if (!$event->isMainRequest() || !$this->isOidcPath($request->getPathInfo())) {
            return;
        }
        $this->logger->error('Pocket ID: {message}', ['message' => $event->getThrowable()->getMessage()]);
        $request->getSession()->getFlashBag()->add('info', 'Pocket ID ist gerade nicht erreichbar. Du kannst dich mit Passwort und Code anmelden.');
        $event->setResponse(new RedirectResponse($this->urls->generate('app_login')));
    }

    private function isOidcPath(string $path): bool
    {
        return \in_array($path, ['/oidc/start', '/oidc/callback'], true);
    }
}
