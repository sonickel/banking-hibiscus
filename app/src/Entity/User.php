<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\UserRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Scheb\TwoFactorBundle\Model\Totp\TotpConfiguration;
use Scheb\TwoFactorBundle\Model\Totp\TotpConfigurationInterface;
use Scheb\TwoFactorBundle\Model\Totp\TwoFactorInterface;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\UserInterface;

#[ORM\Entity(repositoryClass: UserRepository::class)]
#[ORM\Table(name: 'app_user')]
#[ORM\UniqueConstraint(name: 'uniq_app_user_username', columns: ['username'])]
#[ORM\UniqueConstraint(name: 'uniq_app_user_oidc_subject', columns: ['oidc_subject'])]
class User implements UserInterface, PasswordAuthenticatedUserInterface, TwoFactorInterface
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 180)]
    private string $username;

    #[ORM\Column]
    private string $password = '';

    /** TOTP-Geheimnis, verschlüsselt mit App\Security\SecretBox. */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $totpSecretEncrypted = null;

    #[ORM\Column(options: ['default' => false])]
    private bool $totpEnabled = false;

    /** Feste Kennung ("sub") des verknüpften Pocket-ID-Kontos. */
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $oidcSubject = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    /** Entschlüsseltes TOTP-Geheimnis, nur im Speicher (wird nach dem Laden gesetzt). */
    private ?string $totpSecret = null;

    public function __construct(string $username)
    {
        $this->username = $username;
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getUsername(): string
    {
        return $this->username;
    }

    public function getUserIdentifier(): string
    {
        return $this->username;
    }

    /** @return list<string> */
    public function getRoles(): array
    {
        return ['ROLE_USER'];
    }

    public function getPassword(): string
    {
        return $this->password;
    }

    public function setPassword(string $hashedPassword): void
    {
        $this->password = $hashedPassword;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getOidcSubject(): ?string
    {
        return $this->oidcSubject;
    }

    public function linkOidc(string $subject): void
    {
        $this->oidcSubject = $subject;
    }

    public function unlinkOidc(): void
    {
        $this->oidcSubject = null;
    }

    public function getTotpSecretEncrypted(): ?string
    {
        return $this->totpSecretEncrypted;
    }

    /** Wird vom Doctrine-Listener nach dem Laden gesetzt, oder während der Einrichtung. */
    public function withDecryptedTotpSecret(?string $secret): void
    {
        $this->totpSecret = $secret;
    }

    public function enableTotp(string $plainSecret, string $encryptedSecret): void
    {
        $this->totpSecret = $plainSecret;
        $this->totpSecretEncrypted = $encryptedSecret;
        $this->totpEnabled = true;
    }

    public function resetTotp(): void
    {
        $this->totpSecret = null;
        $this->totpSecretEncrypted = null;
        $this->totpEnabled = false;
    }

    public function hasTotpEnabled(): bool
    {
        return $this->totpEnabled && null !== $this->totpSecretEncrypted;
    }

    public function isTotpAuthenticationEnabled(): bool
    {
        return $this->totpEnabled && null !== $this->totpSecret;
    }

    public function getTotpAuthenticationUsername(): string
    {
        return $this->username;
    }

    public function getTotpAuthenticationConfiguration(): ?TotpConfigurationInterface
    {
        if (null === $this->totpSecret) {
            return null;
        }

        return new TotpConfiguration($this->totpSecret, TotpConfiguration::ALGORITHM_SHA1, 30, 6);
    }

    /** Geheimnisse nicht in die Session serialisieren. */
    public function __serialize(): array
    {
        return [
            'id' => $this->id,
            'username' => $this->username,
            'password' => hash('crc32c', $this->password),
        ];
    }

    public function __unserialize(array $data): void
    {
        $this->id = $data['id'];
        $this->username = $data['username'];
        $this->password = $data['password'];
    }
}
