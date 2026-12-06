<?php

declare(strict_types=1);

namespace App\Security;

/**
 * Symmetrische Verschlüsselung (libsodium secretbox) für kleine Geheimnisse in der Datenbank,
 * z. B. das TOTP-Geheimnis. Der Schlüssel liegt nur im Daten-Verzeichnis des Containers.
 */
final class SecretBox
{
    private const PREFIX = 'v1:';

    private readonly string $key;

    public function __construct(#[\SensitiveParameter] string $base64Key)
    {
        $key = base64_decode($base64Key, true);
        if (false === $key || SODIUM_CRYPTO_SECRETBOX_KEYBYTES !== \strlen($key)) {
            throw new \InvalidArgumentException('APP_ENCRYPTION_KEY muss 32 Byte (base64) lang sein.');
        }
        $this->key = $key;
    }

    public function encrypt(#[\SensitiveParameter] string $plaintext): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);

        return self::PREFIX.sodium_bin2base64($nonce.sodium_crypto_secretbox($plaintext, $nonce, $this->key), SODIUM_BASE64_VARIANT_ORIGINAL);
    }

    public function decrypt(string $ciphertext): string
    {
        if (!str_starts_with($ciphertext, self::PREFIX)) {
            throw new \RuntimeException('Unbekanntes Format.');
        }
        $raw = sodium_base642bin(substr($ciphertext, \strlen(self::PREFIX)), SODIUM_BASE64_VARIANT_ORIGINAL);
        $nonce = substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $box = substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $plain = sodium_crypto_secretbox_open($box, $nonce, $this->key);
        if (false === $plain) {
            throw new \RuntimeException('Entschlüsselung fehlgeschlagen.');
        }

        return $plain;
    }
}
