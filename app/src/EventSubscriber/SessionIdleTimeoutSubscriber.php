<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Meldet nach einer Zeit ohne Anfrage ab. PHP räumt alte Sitzungen nicht zuverlässig weg
 * (Debian schaltet die Session-GC ab), deshalb prüft die App das selbst.
 */
final class SessionIdleTimeoutSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private readonly UrlGeneratorInterface $urls,
        #[Autowire('%app.session_idle_seconds%')] private readonly int $idleSeconds,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        // vor der Firewall (Priorität 8), damit der Benutzer gar nicht erst geladen wird
        return [KernelEvents::REQUEST => ['onRequest', 20]];
    }

    public function onRequest(RequestEvent $event): void
    {
        $request = $event->getRequest();
        if (!$event->isMainRequest() || !$request->hasPreviousSession() || str_starts_with($request->getPathInfo(), '/api/agent/')) {
            return;
        }
        $session = $request->getSession();
        $session->start();
        $lastUsed = $session->getMetadataBag()->getLastUsed();
        if ($lastUsed > 0 && time() - $lastUsed > $this->idleSeconds) {
            $session->invalidate();
            $session->getFlashBag()->add('info', 'Du wurdest nach 60 Minuten ohne Aktivität abgemeldet.');
            $event->setResponse(new RedirectResponse($this->urls->generate('app_login')));
        }
    }
}
