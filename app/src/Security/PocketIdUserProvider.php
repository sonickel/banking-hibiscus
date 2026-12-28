<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\User;
use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;
use Symfony\Component\Security\Core\Exception\UnsupportedUserException;
use Symfony\Component\Security\Core\Exception\UserNotFoundException;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Core\User\UserProviderInterface;

/**
 * Findet zur Pocket-ID-Kennung ("sub") den Benutzer der App. Legt nie Benutzer an.
 *
 * @implements UserProviderInterface<User>
 */
final readonly class PocketIdUserProvider implements UserProviderInterface
{
    public function __construct(
        private UserRepository $users,
        private EntityManagerInterface $entityManager,
        private PocketId $pocketId,
        private RequestStack $requestStack,
        private TokenStorageInterface $tokenStorage,
    ) {
    }

    public function loadUserByIdentifier(string $identifier): UserInterface
    {
        $linkUserId = $this->pocketId->consumeLink($this->requestStack->getSession());
        $user = $this->users->findOneBy(['oidcSubject' => $identifier]);

        if (null !== $linkUserId) {
            $current = $this->tokenStorage->getToken()?->getUser();
            if (!$current instanceof User || $current->getId() !== $linkUserId || (null !== $user && $user->getId() !== $linkUserId)) {
                throw new CustomUserMessageAuthenticationException('Pocket ID konnte nicht verknüpft werden. Bitte erneut versuchen.');
            }
            $user = $this->users->find($linkUserId) ?? throw new UserNotFoundException();
            $user->linkOidc($identifier);
            $this->entityManager->flush();
        }

        return $user ?? throw new CustomUserMessageAuthenticationException('Pocket ID ist noch nicht mit deinem Konto verknüpft. Melde dich einmal mit Passwort an und verknüpfe es unter „Anmeldung“.');
    }

    public function refreshUser(UserInterface $user): UserInterface
    {
        // Angemeldete Benutzer lädt immer der normale Provider (app_user) neu.
        throw new UnsupportedUserException();
    }

    public function supportsClass(string $class): bool
    {
        return false;
    }
}
