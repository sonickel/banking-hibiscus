<?php

declare(strict_types=1);

namespace MailAgent\Thunderbird;

/**
 * Findet die Mailordner eines Profils: mbox-Dateien (Standard) und Maildir-Ordner, in ImapMail/ und Mail/.
 * Unterordner liegen in "<Name>.sbd/". Index-Dateien (.msf) und andere Hilfsdateien werden übersprungen.
 */
final class FolderScanner
{
    /** @param list<string> $skip Ordnernamen (Teilstrings, klein), die übersprungen werden */
    public function __construct(private readonly array $skip)
    {
    }

    /** @return list<array{path: string, label: string, type: 'mbox'|'maildir'}> */
    public function folders(string $profile): array
    {
        $out = [];
        foreach (['ImapMail', 'Mail'] as $root) {
            $dir = $profile.'/'.$root;
            if (!is_dir($dir)) {
                continue;
            }
            foreach (self::sortedEntries($dir) as $account) {
                if (is_dir($dir.'/'.$account)) {
                    $this->walk($dir.'/'.$account, $account, $out);
                }
            }
        }

        return $out;
    }

    /** @param list<array{path: string, label: string, type: 'mbox'|'maildir'}> $out */
    private function walk(string $dir, string $label, array &$out): void
    {
        foreach (self::sortedEntries($dir) as $name) {
            $path = $dir.'/'.$name;
            if (is_dir($path)) {
                if (str_ends_with($name, '.sbd')) {
                    $folder = substr($name, 0, -4);
                    if (!$this->skipped($folder)) {
                        $this->walk($path, $label.'/'.$folder, $out);
                    }
                } elseif (is_dir($path.'/cur') && !$this->skipped($name)) {
                    $out[] = ['path' => $path, 'label' => $label.'/'.$name, 'type' => 'maildir'];
                }
                continue;
            }
            if (str_contains($name, '.') || $this->skipped($name) || !is_file($path) || 0 === filesize($path)) {
                continue; // .msf, .dat, .json, filterlog.html, msgFilterRules.dat …
            }
            $out[] = ['path' => $path, 'label' => $label.'/'.$name, 'type' => 'mbox'];
        }
    }

    private function skipped(string $folder): bool
    {
        $f = mb_strtolower($folder);
        foreach ($this->skip as $s) {
            if ('' !== $s && str_contains($f, $s)) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> */
    private static function sortedEntries(string $dir): array
    {
        $entries = array_values(array_diff(scandir($dir) ?: [], ['.', '..']));
        sort($entries);

        return $entries;
    }
}
