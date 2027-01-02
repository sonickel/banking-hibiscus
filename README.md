# Banking (nur lesend)

Selbst gehosteter Ersatz für WISO Mein Geld: Kontostände und Umsätze von Sparkasse und MLP
(später PayPal per CSV) in einer eigenen Web-App, die sich als Programm installieren lässt.

**Die App kann keine Zahlungen ausführen.** Sie liest nur. Siehe [Nur lesend](#nur-lesend).

## Aufbau

Ein Container, eine Datenbank:

| Prozess | Aufgabe |
| --- | --- |
| Hibiscus Payment Server (Java) | ruft Umsätze per FinTS ab, 4x am Tag, schreibt ins Schema `hibiscus` |
| MariaDB | ein Server, zwei Schemas: `hibiscus` und `app` |
| PHP-FPM + Symfony 8.2 | Web-App (Login mit Passwort + Zwei-Faktor, Übersicht, Umsatzsuche) |
| Caddy | Webserver auf Port 8080, setzt Sicherheits-Header, schützt das Hibiscus-Fenster |
| modectl | schaltet Hibiscus zwischen Hintergrund und Fenster um |
| backup | täglich verschlüsseltes Backup nach `BACKUP_DIR` |
| Xvfb, x11vnc, noVNC | nur während "Bankzugang freigeben": Hibiscus mit Fenster im Browser |

Hibiscus bringt die registrierte FinTS-Produkt-ID mit, eine eigene Registrierung ist nicht nötig.

### Bankzugang nur einmal einrichten

Hibiscus als Server und Hibiscus mit Fenster sind dasselbe Programm mit demselben
Arbeitsverzeichnis (Bankzugänge, Konten, verschlüsseltes PIN-Wallet). In der Web-App startet
**Bankzugang → Bankzugang freigeben** Hibiscus mit Fenster und zeigt es hinter dem Login im
Browser. Dort richtest du Sparkasse und MLP einmal ein. **Fertig** startet wieder den
Hintergrund-Dienst mit denselben Daten. Ein zweites Hibiscus auf dem PC ist nicht nötig.

Abrufe startest du standardmäßig selbst mit **„Jetzt abrufen“** auf der Übersicht. Soll Hibiscus
automatisch im Hintergrund abrufen, setze in der `.env` `HIBISCUS_AUTO_SYNC=true` (Intervall:
`HIBISCUS_SYNC_MINUTES`, nachts von 0 bis 6 Uhr nie).

Das Fenster schließt sich spätestens nach `BANK_GUI_MAX_MINUTES` (Standard 30) und auch,
wenn du Hibiscus im Fenster beendest.

Im Fenster läuft nur das Plugin `hibiscus` (ohne Payment Server), damit Hibiscus BLZ, PIN und
TAN abfragen kann. Der Hintergrund-Dienst hat ein **eigenes PIN-Wallet**: Damit er selbst
abrufen kann, trägst du die PIN einmal pro Bankzugang unter **Bankzugang → Hibiscus-Verwaltung
öffnen** ein (Seite `/hibiscus/passports.html` des Payment Servers, nur mit Login + 2FA
erreichbar; Caddy meldet sich dort mit dem Master-Passwort an).

## Starten (lokal, Docker oder Kiri)

Voraussetzungen: Docker Compose oder Kiri, `curl`, `unzip`.

```bash
git clone git@github.com:sonickel/banking-hibiscus.git
cd banking-hibiscus
cp .env.example .env            # Pfade prüfen, v. a. BACKUP_DIR und BACKUP_UID/GID (id -u, id -g)
scripts/hibiscus-download.sh    # lädt hibiscus-server-<version>.zip von willuhn.de, trägt SHA-256 in .env ein
scripts/create-secrets.sh       # Master-Passwort (Hibiscus-Wallet) und Backup-Passwort
docker compose up -d --build    # mit Kiri: dieselben Befehle im Kiri-Kontext
docker compose logs -f          # warten, bis "Modus: server" erscheint
docker compose exec banking console app:user:create andreas
```

Danach <http://localhost:8080> öffnen, anmelden und die Zwei-Faktor-App einrichten
(QR-Code mit Aegis, 2FAS o. Ä. scannen). In Chrome/Chromium/Edge über das Menü
**App installieren** wählen, dann startet Banking wie ein normales Programm.

Beide Passwörter aus `secrets/` gehören in deinen Passwort-Manager. Ohne das Master-Passwort
lässt sich das Hibiscus-Wallet nicht öffnen, ohne das Backup-Passwort kein Backup.

### Daten und Backups

| Einstellung in `.env` | Inhalt |
| --- | --- |
| `DATA_DIR` | Live-Daten: MariaDB, Hibiscus-Arbeitsverzeichnis, interne Schlüssel. Standard: Docker-Volume `banking-data`. **Nicht** in einen Sync-Ordner legen. |
| `DATA_DIR/receipts` | PDF-Rechnungen aus dem Mail-Dienst (im Backup enthalten). |
| `BACKUP_DIR` | tägliches Backup `banking-JJJJMMTT-HHMMSS.tar.gpg` (AES-256), die letzten 14 bleiben. Sicher für OpenCloud: die Datei entsteht als `.part` und wird erst fertig umbenannt. |

Backup sofort erstellen: `docker compose exec banking backup now`

Das Backup enthält alles außer den beiden Passwörtern aus `secrets/`: Datenbank, Hibiscus-Arbeitsverzeichnis,
PDF-Rechnungen und die internen Schlüssel. Backups vor Dezember 2026 (Umzug auf den Pi) enthalten die internen Schlüssel
nicht, danach muss die Zwei-Faktor-Anmeldung neu eingerichtet werden.

Einspielen in eine leere Installation: `docker compose run --rm banking restore banking-....tar.gpg`. Danach wird jeder
Datensatz mit dem Backup verglichen. Vorhandene Daten werden nie überschrieben.

Nur entschlüsseln: `gpg -d banking-....tar.gpg | tar -x` (fragt nach dem Backup-Passwort).

### Nützliche Befehle

```bash
docker compose exec banking console app:user:create andreas   # Passwort neu setzen
docker compose exec banking console app:user:reset-2fa andreas # neues Handy
docker stats banking                                           # RAM-Verbrauch
docker compose exec banking supervisorctl status
```

## Nur lesend

- Die Web-App hat keine Zahlungsfunktionen. Ein Test prüft, dass keine Route mit
  Überweisung/Lastschrift/Zahlung existiert.
- Symfony liest die Bankdaten mit dem Datenbank-Benutzer `app_ro`, der nur `SELECT` auf
  `hibiscus` hat. Schreiben kann die App nur in ihr eigenes Schema `app`.
- Im Hibiscus-Server sind die XML-RPC-Dienste für Überweisungen, Lastschriften und Adressen
  entfernt, ebenso beim Image-Bau die SEPA-Zahlungsklassen aus SOAP (`hibiscus.soap`) und die
  Überweisungs-REST-Schnittstelle (`UeberweisungBean`). Übrig bleiben Konten und Umsätze. Alle
  Schnittstellen lauschen nur im Container auf 127.0.0.1 und brauchen das Master-Passwort.
- Vor jedem Hibiscus-Start schaltet der Container bei allen Konten die Sende-Optionen der
  Synchronisierung ab (fällige Überweisungen/Lastschriften absenden, Daueraufträge).
- Grenze: Im Hibiscus-Fenster (Einrichtung/TAN) sind die Überweisungs-Menüs von Hibiscus
  sichtbar, denn das ist das Originalprogramm. Dort bitte nur Bankzugänge einrichten und Abrufe
  bestätigen. Eine Überweisung bräuchte dort trotzdem immer eine TAN aus deiner App.

## Sicherheit

- Port 8080 nur auf `127.0.0.1` (Standard). MariaDB und Hibiscus-XML-RPC (8090) lauschen nur
  im Container auf 127.0.0.1. x11vnc und websockify haben keinen TCP-Port, nur Unix-Sockets
  in `/run/vnc` (x11vnc nur für `hibiscus`, websockify zusätzlich für Caddy).
- Die Web-App (www-data) kann Hibiscus nur über eine Anfrage-Datei umschalten; `modectl` (root)
  akzeptiert nur `gui`/`server`, ignoriert Symlinks und schreibt den Zustand in ein Verzeichnis,
  in das www-data nicht schreiben kann.
- Login: Passwort (Argon2/bcrypt über Symfony), danach TOTP. Ohne eingerichtetes TOTP führt
  jede Seite zur Einrichtung. Höchstens 5 Fehlversuche je 15 Minuten für Passwort und Code.
- Das TOTP-Geheimnis liegt mit libsodium verschlüsselt in der Datenbank, der Schlüssel nur in
  `DATA_DIR/secrets`.
- Das Hibiscus-Fenster (`/vnc/*`) prüft Caddy bei jeder Anfrage über die App: angemeldet,
  Zwei-Faktor erledigt, und Hibiscus gerade im Fenster-Modus. Sonst 401/403.
- Sitzungscookie `HttpOnly`, `SameSite=Strict`, Abmeldung nach 60 Minuten ohne Aktivität.
- Content-Security-Policy ohne Inline-Skripte, keine externen Quellen.
- Der Service Worker speichert nur Design-Dateien, nie Seiten mit Bankdaten.
- Die Bank-PIN sieht die Web-App nie. Sie liegt im Hibiscus-Wallet, verschlüsselt mit dem
  Master-Passwort aus `secrets/jameica_master`.
- Datenbank-Passwörter und App-Schlüssel erzeugt der Container beim ersten Start selbst.

### Zugriff aus dem Netz

Nur hinter einem Reverse Proxy mit HTTPS. Schritt für Schritt: [Umzug auf den Raspberry Pi](docs/umzug-raspberry-pi.md).

- `TRUSTED_PROXY` in der `.env` ist die IP-Adresse des Proxys. Ist sie gesetzt, lehnt die App Anfragen von allen
  anderen Adressen ab und übernimmt nur von ihm die Angaben zu Browser-Adresse und HTTPS.
- `OIDC_ISSUER`, `OIDC_CLIENT_ID` und `OIDC_CLIENT_SECRET` schalten die Anmeldung mit Passkey über Pocket ID ein.
  Zugelassen ist nur das Pocket-ID-Konto, das du nach dem Login unter **Anmeldung** selbst verknüpft hast.
  Nach dem Passkey wird kein Zwei-Faktor-Code verlangt, nach dem Passwort immer.

## Entwicklung

```bash
cd app
composer install
# MariaDB mit Schemas app, app_test, hibiscus und Benutzern app / app_ro (siehe docker/bin/entrypoint)
php bin/phpunit
```

## Belege aus Mails

Der Mail-Dienst in [`mail-agent/`](mail-agent/README.md) läuft auf dem PC neben Thunderbird. Er sucht zu
Buchungen ohne Beleg die passende Mail, wertet sie mit festen Regeln und lokal mit Ollama aus und schickt nur
das Ergebnis an die App (`/api/agent/*`, eigener Schlüssel, nur Belege anlegen). Die App zeigt die Belege im
Detailbereich der Umsätze und unter **Belege**; die Umsatzsuche findet auch Artikel und Bestellnummern.

## Töpfe

Unter **Töpfe** verwaltest du Geld, das dir nicht gehört oder das du für etwas zurücklegst. Ein Topf hat einen
eigenen Stand aus zugeordneten Buchungen (ganz, als Teilbetrag über „Aufteilen“ oder per Regel) und Einträgen
von Hand. Gehört das Geld jemand anderem, zählt es nicht in „Dein Geld“, Auswertung und Prognose. Kontostände
und der Verlauf unter Umsätze zeigen weiterhin, was wirklich auf den Konten liegt. Auf der Seite eines Topfs gibt es
einen Auszug als PDF, auf Wunsch nur für einen Zeitraum.

## Offen / nächste Schritte

1. Auf dem eigenen Rechner prüfen: Server- und Fenster-Modus teilen sich die Daten, pushTAN bei
   Sparkasse und MLP, RAM messen (`docker stats`).
2. Abruf auf Knopfdruck aus der Web-App (XML-RPC, nur `konto`/`umsatz`).
3. PayPal-CSV-Import und Abgleich mit den PayPal-Lastschriften.
4. Kategorien, Regeln, Auswertungen.
