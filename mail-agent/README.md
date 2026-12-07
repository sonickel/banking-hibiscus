# Mail-Dienst

Läuft auf deinem PC neben Thunderbird. Er sucht zu jeder Buchung ohne Beleg die passende Mail
(Rechnung, Bestellung, Zahlungsbeleg, Abo) und schickt nur das Ergebnis an die Banking-App.
Die Mails selbst und die KI bleiben auf dem PC.

- **Nur lesend:** Thunderbird-Dateien werden nur gelesen. Der Dienst sendet, löscht und verschiebt keine Mails und braucht kein Mail-Passwort.
- **KI nur lokal:** Ollama auf `127.0.0.1`. Ohne Ollama arbeitet der Dienst nur mit festen Regeln (Amazon, eBay, PayPal, Rechnungsnummern).
- **Eigener Schlüssel:** Damit sieht der Dienst nur Buchungen ohne Beleg (Datum, Betrag, Empfänger, Zweck) und kann nur Belege anlegen.

Schneller Lauf ohne KI: `bin/mail-agent run --no-ai` (nur feste Regeln für Amazon, eBay, PayPal und Rechnungsnummern).
Amazon-Bestellungen gehen noch schneller und vollständiger über den Import der Amazon-Bestellhistorie in der App (Belege).

## Ablauf

1. `index`: liest neue Mails aus allen Thunderbird-Konten in einen lokalen Index (`var/index.sqlite`): Absender, Datum, Betreff und alle Beträge aus Text und PDF-Anhang. Kein Mailtext. Papierkorb, Spam, Entwürfe und Gesendet werden übersprungen. Dieselbe Mail in mehreren Ordnern (Gmail „Alle Nachrichten“, Umzug zu Mailbox.org) zählt einmal.
2. `run`: holt die Buchungen ohne Beleg, sucht je Buchung Mails mit genau diesem Betrag im Zeitraum 45 Tage davor bis 10 Tage danach und bewertet Absender, Betreff und Datum. Nur passende Mails werden ausgewertet: erst feste Regeln, dann Ollama. Eindeutige Treffer verknüpft die App direkt, unsichere erscheinen unter **Belege → Zum Prüfen**.

## Einrichtung (Debian)

```sh
sudo apt install php-cli php-sqlite3 php-mbstring php-curl php-xml poppler-utils composer
cd banking-hibiscus/mail-agent
composer install --no-dev
```

**Schlüssel:** In der Web-App unter **Belege → Mail-Dienst → Schlüssel erzeugen**. Dann `.env.local` anlegen:

```sh
AGENT_TOKEN=bka_…
# nur nötig, wenn die App nicht unter http://localhost:8080 läuft
SERVER_URL=http://localhost:8080
```

**Ollama (lokale KI):**

```sh
curl -fsSL https://ollama.com/install.sh | sh
ollama pull qwen3.5:4b
```

`qwen3.5:4b` (etwa 3,4 GB) passt mit Platz für lange Mails ganz in die 6 GB der RTX 3060.
`qwen3.5:9b` (etwa 6,6 GB) ist genauer, passt aber nicht ganz in den Grafikspeicher und läuft dann teils
auf der CPU, also langsamer. Vergleichen: `OLLAMA_MODEL=qwen3.5:9b bin/mail-agent run --dry-run --limit 20`.
Ein anderes Modell stellst du dauerhaft mit `OLLAMA_MODEL=…` in `.env.local` ein. Ohne Ollama: `OLLAMA_URL=` (leer).

**Prüfen:**

```sh
bin/mail-agent check          # Profil, Ordner, App, Ollama
bin/mail-agent index -v       # erster Index (Minuten)
bin/mail-agent run --dry-run --limit 20   # zeigt Ergebnisse, sendet nichts
bin/mail-agent run            # sendet
```

**Regelmäßig:** `bin/install-timer` richtet einen systemd-Timer für deinen Benutzer ein (alle 30 Minuten).
Entfernen mit `bin/install-timer --remove`.

## Einstellungen

| Datei | Inhalt |
| --- | --- |
| `.env.local` | Schlüssel, Server-Adresse, Thunderbird-Profil, Ollama, Monate zurück (Standard 24) |
| `config/agent.local.yaml` | eigene Ergänzungen zu `config/agent.yaml`: weitere übersprungene Ordner und Absender, Belegwörter, Händlernamen. Listen werden ergänzt, nicht ersetzt. |

Beispiel `config/agent.local.yaml`:

```yaml
skip_folders:
  - BG Hubland
```

Ordner, die übersprungen werden, nimmt der nächste Lauf auch wieder aus dem Index.

Das Thunderbird-Profil wird automatisch gefunden (`~/.thunderbird`, Flatpak, Snap). Die IMAP-Konten
müssen „Nachrichten für alle Ordner dieses Kontos auf diesem Computer bereithalten“ eingeschaltet haben.

Index zurücksetzen: `rm -r var/`. Danach liest der Dienst alles neu; schon gesendete Belege werden
in der App nur aktualisiert, nicht doppelt angelegt.
