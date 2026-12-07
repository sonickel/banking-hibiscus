<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\User;
use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

#[AsCommand(name: 'app:user:create', description: 'Legt einen Benutzer an oder setzt sein Passwort neu')]
final class CreateUserCommand
{
    public function __construct(
        private readonly UserRepository $users,
        private readonly EntityManagerInterface $entityManager,
        private readonly UserPasswordHasherInterface $hasher,
    ) {
    }

    public function __invoke(SymfonyStyle $io, #[Argument('Benutzername')] string $username): int
    {
        if (!preg_match('/^[A-Za-z0-9._-]{3,64}$/', $username)) {
            $io->error('Benutzername: 3 bis 64 Zeichen, nur Buchstaben, Ziffern, Punkt, Minus, Unterstrich.');

            return Command::INVALID;
        }

        $password = (string) $io->askHidden('Passwort (mindestens 12 Zeichen)');
        if (mb_strlen($password) < 12) {
            $io->error('Das Passwort ist zu kurz.');

            return Command::INVALID;
        }
        if ($password !== (string) $io->askHidden('Passwort wiederholen')) {
            $io->error('Die Passwörter stimmen nicht überein.');

            return Command::INVALID;
        }

        $user = $this->users->findOneByUsername($username);
        $isNew = null === $user;
        $user ??= new User($username);
        $user->setPassword($this->hasher->hashPassword($user, $password));
        $this->entityManager->persist($user);
        $this->entityManager->flush();

        $io->success($isNew
            ? sprintf('Benutzer "%s" angelegt. Beim ersten Login wird die Zwei-Faktor-App eingerichtet.', $username)
            : sprintf('Passwort für "%s" geändert.', $username));

        return Command::SUCCESS;
    }
}
