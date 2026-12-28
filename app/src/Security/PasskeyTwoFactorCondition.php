<?php

declare(strict_types=1);

namespace App\Security;

use Scheb\TwoFactorBundle\Security\TwoFactor\AuthenticationContextInterface;
use Scheb\TwoFactorBundle\Security\TwoFactor\Condition\TwoFactorConditionInterface;

/**
 * Nach einer Anmeldung mit Passkey (Pocket ID) wird kein TOTP-Code verlangt: Der Passkey ist an das
 * Gerät und die Adresse gebunden. Nach dem Passwort bleibt der Code Pflicht.
 */
final class PasskeyTwoFactorCondition implements TwoFactorConditionInterface
{
    public function shouldPerformTwoFactorAuthentication(AuthenticationContextInterface $context): bool
    {
        // Das Attribut setzt nur der OIDC-Login von Symfony, nachdem er das ID-Token geprüft hat.
        return !$context->getToken()->hasAttribute('oidc_id_token');
    }
}
