<?php

declare(strict_types=1);

namespace MailAgent\Thunderbird;

/** Findet das Thunderbird-Profil (normal, Flatpak, Snap) über profiles.ini. */
final class ProfileFinder
{
    /** @return list<string> mögliche Thunderbird-Basisordner */
    public static function baseDirs(string $home): array
    {
        return [
            $home.'/.thunderbird',
            $home.'/.var/app/org.mozilla.Thunderbird/.thunderbird',
            $home.'/snap/thunderbird/common/.thunderbird',
        ];
    }

    public static function find(?string $configured, ?string $home = null): string
    {
        if (null !== $configured) {
            if (!is_dir($configured)) {
                throw new \RuntimeException("Thunderbird-Profil nicht gefunden: $configured");
            }

            return rtrim($configured, '/');
        }
        $home ??= (string) (getenv('HOME') ?: posix_getpwuid(posix_geteuid())['dir'] ?? '');
        foreach (self::baseDirs($home) as $base) {
            $ini = $base.'/profiles.ini';
            if (!is_file($ini)) {
                continue;
            }
            $profile = self::fromIni($base, (string) file_get_contents($ini));
            if (null !== $profile) {
                return $profile;
            }
        }
        throw new \RuntimeException('Kein Thunderbird-Profil gefunden. Bitte THUNDERBIRD_PROFILE in .env.local setzen.');
    }

    /** Standardprofil aus profiles.ini (Install-Abschnitt vor Default=1, sonst erstes Profil). */
    public static function fromIni(string $base, string $ini): ?string
    {
        $sections = parse_ini_string($ini, true, INI_SCANNER_RAW) ?: [];
        $install = $default = $others = [];
        foreach ($sections as $name => $s) {
            if (str_starts_with((string) $name, 'Install') && isset($s['Default'])) {
                $install[] = [(string) $s['Default'], true];
            } elseif (str_starts_with((string) $name, 'Profile') && isset($s['Path'])) {
                $entry = [(string) $s['Path'], '1' === (string) ($s['IsRelative'] ?? '1')];
                if ('1' === (string) ($s['Default'] ?? '0')) {
                    $default[] = $entry;
                } else {
                    $others[] = $entry;
                }
            }
        }
        $candidates = [...$install, ...$default, ...$others];
        foreach ($candidates as [$path, $relative]) {
            $dir = $relative && !str_starts_with($path, '/') ? $base.'/'.$path : $path;
            if (is_dir($dir)) {
                return rtrim($dir, '/');
            }
        }

        return null;
    }
}
