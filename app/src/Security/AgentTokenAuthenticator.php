<?php

declare(strict_types=1);

namespace App\Security;

use App\Receipt\AgentTokenRepository;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Security\Http\Authenticator\AbstractAuthenticator;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;
use Symfony\Component\Security\Http\EntryPoint\AuthenticationEntryPointInterface;

/**
 * Anmeldung des Mail-Dienstes per "Authorization: Bearer bka_…". Der Dienst bekommt nur ROLE_MAIL_AGENT
 * und erreicht damit ausschließlich /api/agent/* (offene Buchungen lesen, Belege anlegen).
 */
final class AgentTokenAuthenticator extends AbstractAuthenticator implements AuthenticationEntryPointInterface
{
    public function __construct(private readonly AgentTokenRepository $tokens)
    {
    }

    public function supports(Request $request): ?bool
    {
        return true;
    }

    public function authenticate(Request $request): Passport
    {
        $header = (string) $request->headers->get('Authorization', '');
        if (!preg_match('/^Bearer\s+(\S+)$/', $header, $m)) {
            throw new CustomUserMessageAuthenticationException('Schlüssel fehlt');
        }
        $id = $this->tokens->verify($m[1]);
        if (null === $id) {
            throw new CustomUserMessageAuthenticationException('Schlüssel ungültig');
        }

        return new SelfValidatingPassport(new UserBadge('mail-agent-'.$id, static fn (string $name) => new InMemoryUser($name, null, ['ROLE_MAIL_AGENT'])));
    }

    public function onAuthenticationSuccess(Request $request, TokenInterface $token, string $firewallName): ?Response
    {
        return null;
    }

    public function onAuthenticationFailure(Request $request, AuthenticationException $exception): ?Response
    {
        return new JsonResponse(['error' => $exception->getMessageKey()], Response::HTTP_UNAUTHORIZED);
    }

    public function start(Request $request, ?AuthenticationException $authException = null): Response
    {
        return new JsonResponse(['error' => 'Schlüssel fehlt'], Response::HTTP_UNAUTHORIZED);
    }
}
