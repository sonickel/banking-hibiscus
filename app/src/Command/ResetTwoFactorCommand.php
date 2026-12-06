<?php

declare(strict_types=1);

namespace App\Command;

use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'app:user:reset-2fa', description: 'Setzt die Zwei-Faktor-Anmeldung zurück (z. B. bei neuem Handy)')]
final class ResetTwoFactorCommand
{
    public function __construct(
        private readonly UserRepository $users,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    public function __invoke(SymfonyStyle $io, #[Argument('Benutzername')] string $username): int
    {
        $user = $this->users->findOneByUsername($username);
        if (null === $user) {
            $io->error('Benutzer nicht gefunden.');

            return Command::FAILURE;
        }
        $user->resetTotp();
        $this->entityManager->flush();
        $io->success('Zwei-Faktor zurückgesetzt. Beim nächsten Login wird sie neu eingerichtet.');

        return Command::SUCCESS;
    }
}
