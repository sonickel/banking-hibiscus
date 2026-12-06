<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsEntityListener;
use Doctrine\ORM\Events;

/** Entschlüsselt das TOTP-Geheimnis, sobald ein Benutzer aus der Datenbank geladen wird. */
#[AsEntityListener(event: Events::postLoad, method: 'postLoad', entity: User::class)]
final class UserTotpSecretListener
{
    public function __construct(private readonly SecretBox $secretBox)
    {
    }

    public function postLoad(User $user): void
    {
        $encrypted = $user->getTotpSecretEncrypted();
        $user->withDecryptedTotpSecret(null === $encrypted ? null : $this->secretBox->decrypt($encrypted));
    }
}
