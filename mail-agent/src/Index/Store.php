<?php

declare(strict_types=1);

namespace MailAgent\Index;

/**
 * Lokale Merkliste (SQLite): Index der Mails (nur Kopfdaten und gefundene Beträge, kein Mailtext)
 * und welche Mail zu welcher Buchung schon ausgewertet wurde.
 */
final class Store
{
    private \PDO $db;

    public function __construct(string $dir)
    {
        if (!is_dir($dir) && !mkdir($dir, 0o700, true) && !is_dir($dir)) {
            throw new \RuntimeException("Kann $dir nicht anlegen");
        }
        $this->db = new \PDO('sqlite:'.$dir.'/index.sqlite', null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC]);
        @chmod($dir.'/index.sqlite', 0o600);
        $this->db->exec('PRAGMA journal_mode = WAL');
        $this->db->exec('CREATE TABLE IF NOT EXISTS folders (path TEXT PRIMARY KEY, size INTEGER NOT NULL, scanned_to INTEGER NOT NULL)');
        $this->db->exec('CREATE TABLE IF NOT EXISTS mails (
            id INTEGER PRIMARY KEY, folder TEXT NOT NULL, offset INTEGER NOT NULL, length INTEGER NOT NULL,
            mail_hash TEXT NOT NULL, date TEXT, sender TEXT NOT NULL, subject TEXT NOT NULL,
            amounts TEXT NOT NULL, has_pdf INTEGER NOT NULL, hint INTEGER NOT NULL)');
        $this->db->exec('CREATE INDEX IF NOT EXISTS mails_date ON mails (date)');
        $this->db->exec('CREATE INDEX IF NOT EXISTS mails_hash ON mails (mail_hash)');
        $this->db->exec('CREATE INDEX IF NOT EXISTS mails_folder ON mails (folder)');
        $this->db->exec('CREATE TABLE IF NOT EXISTS evaluations (umsatz_id INTEGER NOT NULL, mail_hash TEXT NOT NULL,
            outcome TEXT NOT NULL, detail TEXT, at TEXT NOT NULL, PRIMARY KEY (umsatz_id, mail_hash))');
    }

    public function pdo(): \PDO
    {
        return $this->db;
    }

    /** @return array{size: int, scanned_to: int}|null */
    public function folder(string $path): ?array
    {
        $st = $this->db->prepare('SELECT size, scanned_to FROM folders WHERE path = ?');
        $st->execute([$path]);
        $row = $st->fetch();

        return false === $row ? null : ['size' => (int) $row['size'], 'scanned_to' => (int) $row['scanned_to']];
    }

    public function setFolder(string $path, int $size, int $scannedTo): void
    {
        $this->db->prepare('INSERT INTO folders (path, size, scanned_to) VALUES (?, ?, ?) ON CONFLICT(path) DO UPDATE SET size = excluded.size, scanned_to = excluded.scanned_to')
            ->execute([$path, $size, $scannedTo]);
    }

    public function forgetFolder(string $path): void
    {
        $this->db->prepare('DELETE FROM mails WHERE folder = ?')->execute([$path]);
        $this->db->prepare('DELETE FROM folders WHERE path = ?')->execute([$path]);
    }

    /**
     * Entfernt alle Mails aus Ordnern, die nicht in der Liste stehen (Maildir: Dateien darunter).
     *
     * @param list<string> $keep
     *
     * @return int Anzahl entfernter Mails
     */
    public function forgetFoldersExcept(array $keep): int
    {
        $removed = 0;
        foreach ($this->db->query('SELECT DISTINCT folder FROM mails')->fetchAll(\PDO::FETCH_COLUMN) as $folder) {
            $inside = false;
            foreach ($keep as $k) {
                if ($folder === $k || str_starts_with($folder, $k.'/')) {
                    $inside = true;
                    break;
                }
            }
            if (!$inside) {
                $st = $this->db->prepare('DELETE FROM mails WHERE folder = ?');
                $st->execute([$folder]);
                $removed += $st->rowCount();
            }
        }
        $this->db->exec('DELETE FROM folders WHERE path NOT IN (SELECT DISTINCT folder FROM mails)');

        return $removed;
    }

    public function hasMailAt(string $folder, int $offset): bool
    {
        $st = $this->db->prepare('SELECT 1 FROM mails WHERE folder = ? AND offset = ?');
        $st->execute([$folder, $offset]);

        return false !== $st->fetchColumn();
    }

    /** @param array{folder: string, offset: int, length: int, mail_hash: string, date: ?string, sender: string, subject: string, amounts: string, has_pdf: bool, hint: bool} $m */
    public function addMail(array $m): void
    {
        $this->db->prepare('INSERT INTO mails (folder, offset, length, mail_hash, date, sender, subject, amounts, has_pdf, hint) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$m['folder'], $m['offset'], $m['length'], $m['mail_hash'], $m['date'], $m['sender'], $m['subject'], $m['amounts'], (int) $m['has_pdf'], (int) $m['hint']]);
    }

    /**
     * Mails mit genau diesem Betrag in einem Zeitfenster, je Mail nur ein Fundort.
     *
     * @return list<array<string, mixed>>
     */
    public function candidates(int $cents, string $from, string $to): array
    {
        $st = $this->db->prepare('SELECT * FROM mails WHERE amounts LIKE ? AND date >= ? AND date <= ? GROUP BY mail_hash ORDER BY date');
        $st->execute(['%,'.$cents.',%', $from, $to.' 23:59:59']);

        return $st->fetchAll();
    }

    /** @return array<string, string> mail_hash => outcome für eine Buchung */
    public function evaluated(int $umsatzId): array
    {
        $st = $this->db->prepare('SELECT mail_hash, outcome FROM evaluations WHERE umsatz_id = ?');
        $st->execute([$umsatzId]);

        return $st->fetchAll(\PDO::FETCH_KEY_PAIR);
    }

    /** Mails, die schon einer Buchung als Beleg geschickt wurden (eine Mail gehört zu höchstens einer Buchung). */
    public function isUsed(string $mailHash): bool
    {
        $st = $this->db->prepare("SELECT 1 FROM evaluations WHERE mail_hash = ? AND outcome = 'sent'");
        $st->execute([$mailHash]);

        return false !== $st->fetchColumn();
    }

    public function remember(int $umsatzId, string $mailHash, string $outcome, ?string $detail = null): void
    {
        $this->db->prepare('INSERT OR REPLACE INTO evaluations (umsatz_id, mail_hash, outcome, detail, at) VALUES (?, ?, ?, ?, ?)')
            ->execute([$umsatzId, $mailHash, $outcome, $detail, date('Y-m-d H:i:s')]);
    }

    /** Alle gesendeten Belege mit PDF-Anhang zum erneuten Hochladen vormerken. */
    public function markPdfsPending(): int
    {
        return (int) $this->db->exec("UPDATE evaluations SET detail = 'pdf-offen' WHERE outcome = 'sent'
            AND mail_hash IN (SELECT mail_hash FROM mails WHERE has_pdf = 1)");
    }

    /** @return list<array<string, mixed>> gesendete Belege, deren PDF noch fehlt, mit Fundort der Mail */
    public function pendingPdfs(): array
    {
        return $this->db->query("SELECT e.umsatz_id, e.mail_hash, m.folder, m.offset, m.length FROM evaluations e
            JOIN mails m ON m.mail_hash = e.mail_hash WHERE e.outcome = 'sent' AND e.detail = 'pdf-offen' GROUP BY e.mail_hash")->fetchAll();
    }

    /** @return array{mails: int, unique: int, folders: int, with_amounts: int, evaluated: int, sent: int} */
    public function stats(): array
    {
        $q = fn (string $sql) => (int) $this->db->query($sql)->fetchColumn();

        return [
            'mails' => $q('SELECT COUNT(*) FROM mails'),
            'unique' => $q('SELECT COUNT(DISTINCT mail_hash) FROM mails'),
            'folders' => $q('SELECT COUNT(*) FROM folders'),
            'with_amounts' => $q("SELECT COUNT(DISTINCT mail_hash) FROM mails WHERE amounts <> ''"),
            'evaluated' => $q('SELECT COUNT(*) FROM evaluations'),
            'sent' => $q("SELECT COUNT(*) FROM evaluations WHERE outcome = 'sent'"),
        ];
    }

    /** @return array<string, mixed>|null */
    public function mail(int $id): ?array
    {
        $st = $this->db->prepare('SELECT * FROM mails WHERE id = ?');
        $st->execute([$id]);
        $row = $st->fetch();

        return false === $row ? null : $row;
    }
}
