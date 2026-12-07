<?php

declare(strict_types=1);

namespace App\Controller;

use Scheb\TwoFactorBundle\Model\Totp\TotpConfiguration;
use Scheb\TwoFactorBundle\Model\Totp\TotpConfigurationInterface;
use Scheb\TwoFactorBundle\Model\Totp\TwoFactorInterface;

/** Noch nicht gespeichertes TOTP-Geheimnis, nur um den ersten Code zu prüfen. */
final class TotpCandidate implements TwoFactorInterface
{
    public function __construct(
        private readonly string $username,
        #[\SensitiveParameter] private readonly string $secret,
    ) {
    }

    public function isTotpAuthenticationEnabled(): bool
    {
        return true;
    }

    public function getTotpAuthenticationUsername(): string
    {
        return $this->username;
    }

    public function getTotpAuthenticationConfiguration(): TotpConfigurationInterface
    {
        return new TotpConfiguration($this->secret, TotpConfiguration::ALGORITHM_SHA1, 30, 6);
    }
}
