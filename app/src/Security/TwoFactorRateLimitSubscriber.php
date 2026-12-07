<?php

declare(strict_types=1);

namespace App\Security;

use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * Begrenzt die Eingabe von Zwei-Faktor-Codes (Anmeldung und Einrichtung) auf 5 Versuche
 * in 15 Minuten pro IP-Adresse, damit der 6-stellige Code nicht durchprobiert werden kann.
 */
final class TwoFactorRateLimitSubscriber implements EventSubscriberInterface
{
    private const PATHS = ['/2fa_check', '/sicherheit/zwei-faktor'];

    public function __construct(
        #[Target('two_factor')] private readonly RateLimiterFactoryInterface $twoFactorLimiter,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        // vor der Firewall (Priorität 8), damit auch der Login-Check von scheb erfasst wird
        return [KernelEvents::REQUEST => ['onRequest', 16]];
    }

    public function onRequest(RequestEvent $event): void
    {
        $request = $event->getRequest();
        if (!$event->isMainRequest() || !$request->isMethod('POST') || !\in_array($request->getPathInfo(), self::PATHS, true)) {
            return;
        }

        $limit = $this->twoFactorLimiter->create($request->getClientIp() ?? 'unknown')->consume();
        if (!$limit->isAccepted()) {
            $event->setResponse(new Response(
                'Zu viele Versuche. Bitte in ein paar Minuten erneut versuchen.',
                Response::HTTP_TOO_MANY_REQUESTS,
                ['Retry-After' => (string) max(1, $limit->getRetryAfter()->getTimestamp() - time()), 'Content-Type' => 'text/plain; charset=UTF-8'],
            ));
        }
    }
}
