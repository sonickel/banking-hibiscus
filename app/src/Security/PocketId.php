<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\User;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

/**
 * Einstellungen der Anmeldung über Pocket ID und der Merker für das erstmalige Verknüpfen.
 *
 * Ein unbekanntes Pocket-ID-Konto bekommt nie automatisch Zugriff. Verknüpft wird nur, wenn der
 * Benutzer vollständig angemeldet ist und das Verknüpfen in derselben Sitzung selbst gestartet hat.
 */
final readonly class PocketId
{
    private const LINK_KEY = 'pocket_id_link';
    private const LINK_SECONDS = 600;

    public function __construct(private string $issuer, private string $clientId)
    {
    }

    public function isEnabled(): bool
    {
        return '' !== $this->issuer && '' !== $this->clientId;
    }

    public function beginLink(SessionInterface $session, User $user): void
    {
        $session->set(self::LINK_KEY, ['user' => $user->getId(), 'until' => time() + self::LINK_SECONDS]);
    }

    /** Benutzer-Nummer, für die gerade verknüpft werden darf. Gilt nur einmal. */
    public function consumeLink(SessionInterface $session): ?int
    {
        $link = $session->remove(self::LINK_KEY);

        return \is_array($link) && ($link['until'] ?? 0) >= time() ? $link['user'] ?? null : null;
    }
}
