<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use App\Entity\User;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/** Solange kein Zwei-Faktor-Code eingerichtet ist, führt jede Seite zur Einrichtung. */
final class RequireTwoFactorSetupSubscriber implements EventSubscriberInterface
{
    private const ALLOWED_ROUTES = ['app_2fa_setup', 'app_logout', 'app_login', '_wdt', '_profiler'];

    public function __construct(
        private readonly Security $security,
        private readonly UrlGeneratorInterface $urlGenerator,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        // nach der Firewall (Priorität 8)
        return [KernelEvents::REQUEST => ['onRequest', 0]];
    }

    public function onRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }
        $route = (string) $event->getRequest()->attributes->get('_route');
        if (\in_array($route, self::ALLOWED_ROUTES, true) || str_starts_with($route, '2fa_') || 'app_vnc_auth' === $route) {
            return;
        }
        $user = $this->security->getUser();
        if ($user instanceof User && !$user->hasTotpEnabled()) {
            $event->setResponse(new RedirectResponse($this->urlGenerator->generate('app_2fa_setup')));
        }
    }
}
