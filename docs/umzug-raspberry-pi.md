# Umzug auf den Raspberry Pi

Adressen (`example.com`, `10.0.0.x`) sind Beispiele und durch die eigenen zu ersetzen.

Ziel: Die App läuft in einem eigenen LXC (`10.0.0.28`), ein nginx im Heimnetz (`10.0.0.36`) macht HTTPS,
angemeldet wird mit Passkey über Pocket ID. Erreichbar ist sie nur im Heimnetz unter `https://bank.example.com`.

```
Browser ──HTTPS──> nginx 10.0.0.36 ──> Banking 10.0.0.28:8080
   └────HTTPS────> Pocket ID (id.example.com) bestätigt den Passkey
```

Deine Daten auf dem PC werden beim Umzug nur gelesen. Bis du sie selbst löschst, kannst du jederzeit zurück.
Plane eine gute Stunde ein. Die App steht erst ab Schritt 4 still.

## 1. LXC anlegen

Unprivilegiert ( Debian 13, `nesting=1,keyctl=1`), mit

- IP `10.0.0.28/24`, Gateway und DNS `10.0.0.1` (DNS wichtig: die App muss `id.example.com` finden)
- 2 Kerne, 2048 MB RAM, 16 GB Platte
- deinem SSH-Schlüssel für root

Im LXC Docker wie gewohnt installieren, dazu `apt install rsync`.

## 2. nginx und DNS

1. [`deploy/raspberry-pi/nginx-bank.conf`](../deploy/raspberry-pi/nginx-bank.conf) auf dem Proxy als
   `/etc/nginx/sites-available/bank.example.com` ablegen. Die zwei Zertifikat-Zeilen aus einer vorhandenen Site übernehmen.
2. Aktivieren:
   ```bash
   ln -s /etc/nginx/sites-available/bank.example.com /etc/nginx/sites-enabled/
   nginx -t && systemctl reload nginx
   ```
3. Im Router einen lokalen DNS-Eintrag `bank.example.com` → `10.0.0.36` anlegen.
   Keinen öffentlichen DNS-Eintrag anlegen, die App bleibt intern.

## 3. Client in Pocket ID

Unter **Clients → Client hinzufügen**:

1. Name `Banking`, Typ **Vertraulich**, Callback-URL `https://bank.example.com/oidc/callback`, dann **Client erstellen**.
2. **Client-Geheimnis** und **Client-ID** kopieren. Das Geheimnis wird nur einmal angezeigt.
3. Weiter unten **PKCE** und **Erneute Authentifizierung erforderlich** einschalten, **Speichern**.
   Mit der zweiten Option fragt jede Anmeldung nach dem Passkey, auch wenn du bei Pocket ID noch angemeldet bist.
4. Reiter **Zugriff**: Eine Gruppe zulassen, in der nur du bist (z. B. neue Gruppe `banking`).
   Ohne diesen Schritt kann sich niemand anmelden.

Die App lässt trotzdem nur das Konto herein, das du in Schritt 6 verknüpfst.

## 4. Daten auf dem PC sichern

Im Ordner `banking-hibiscus` auf dem PC. Zuerst auf den neuen Stand bringen, denn erst dieser sichert alles für den Umzug:

```bash
git switch main && git pull
docker compose up -d --build
docker compose logs -f                        # warten, bis "Modus: server" erscheint, dann Strg+C
docker compose exec banking backup umzug
```

`backup umzug` hält die App an, damit danach nichts mehr dazukommt, und schreibt `banking-….tar.gpg` nach `BACKUP_DIR`.
Am Ende steht eine Liste mit der Anzahl der Datensätze je Tabelle. Lass das Fenster offen, du vergleichst sie gleich.

Danach den Container ganz stoppen, sonst startet er beim nächsten Neustart des PCs wieder:

```bash
docker compose stop
```

## 5. Auf den Pi übertragen und einspielen

Auf dem PC (kopiert Programm, `.env`, die beiden Passwörter aus `secrets/` und das Backup):

```bash
ssh root@10.0.0.28 mkdir -p /opt/banking-hibiscus /opt/banking-backup
rsync -a --exclude mail-agent --exclude app/vendor --exclude app/var ./ root@10.0.0.28:/opt/banking-hibiscus/
rsync -a "$(ls -t PFAD-AUS-BACKUP_DIR/banking-*.tar.gpg | head -1)" root@10.0.0.28:/opt/banking-backup/
```

Im LXC in `/opt/banking-hibiscus/.env` diese Werte ändern oder ergänzen, den Rest so lassen:

```ini
DATA_DIR=banking-data
BACKUP_DIR=/opt/banking-backup
BACKUP_UID=0
BACKUP_GID=0
BIND_ADDRESS=0.0.0.0
PUBLIC_URL=https://bank.example.com
TRUSTED_PROXY=10.0.0.36
MEM_LIMIT=1g
OIDC_ISSUER=https://id.example.com
OIDC_CLIENT_ID=…            # aus Schritt 3
OIDC_CLIENT_SECRET=…        # aus Schritt 3
```

Dann im LXC:

```bash
cd /opt/banking-hibiscus && chmod 600 .env secrets/*
docker compose build                          # auf dem Pi etwa 10 bis 20 Minuten
ls /opt/banking-backup                        # Dateiname für die nächste Zeile
docker compose run --rm banking restore banking-JJJJMMTT-HHMMSS.tar.gpg
```

`restore` prüft die Prüfsummen aller Dateien, spielt die Datenbank ein, liest sie wieder aus und vergleicht jeden
Datensatz mit dem Backup. Es muss **„Alle … Datensätze stimmen mit dem Backup überein“** erscheinen. Vergleiche
zusätzlich die Liste mit der aus Schritt 4. Bei einem Fehler räumt es wieder auf und du kannst es wiederholen.
Vorhandene Daten überschreibt es nie.

```bash
docker compose up -d
```

## 6. Anmelden und Passkey verknüpfen

1. `https://bank.example.com` öffnen und einmal wie bisher mit Passwort und Code anmelden.
2. Links **Anmeldung → Mit Pocket ID verknüpfen**. Ab jetzt reicht **Mit Passkey anmelden**.
3. Auf der Übersicht **Jetzt abrufen** ausprobieren. Es kann sein, dass die Bank dabei eine pushTAN verlangt.
4. Die alte installierte App (`localhost:8080`) entfernen und die neue Adresse als App installieren.

Passwort und Code bleiben als Notzugang, falls Pocket ID einmal ausfällt.

## 7. Mail-Dienst umstellen

Er bleibt auf dem PC. In `mail-agent/.env.local` die Adresse ändern, der Schlüssel gilt weiter:

```ini
SERVER_URL=https://bank.example.com
```

Prüfen mit `bin/mail-agent check`.

## Zurück zum PC

Solange du auf dem Pi noch nichts Neues eingegeben hast: im LXC `docker compose stop`, auf dem PC `docker compose up -d`.
Lass nie beide gleichzeitig laufen, sonst laufen die Daten auseinander. Wenn auf dem Pi einige Wochen alles stimmt,
kannst du die alten Daten auf dem PC mit `docker compose down -v` löschen. **Das ist endgültig.**

## Betrieb

- **Update:** neuen Stand holen, dann `docker compose up -d --build`. Das Image wird selbst gebaut, das tägliche automatische
  `docker compose pull` deiner anderen Dienste passt hier deshalb nicht.
- **Neuen Stand holen:** im LXC `git pull https://github.com/sonickel/banking-hibiscus.git main`. `.env` und `secrets/`
  bleiben dabei unberührt. Ist das Repo privat, geht das nur mit einem Deploy Key (nur lesend) auf GitHub.
- **Backup:** täglich verschlüsselt nach `/opt/banking-backup`, dazu dein nächtlicher vzdump des ganzen LXC.

## Wenn etwas klemmt

| Anzeige | Ursache |
| --- | --- |
| 403 von nginx | Zugriff nicht aus `10.0.0.0/24`, oder der lokale DNS-Eintrag fehlt und der Browser geht über die öffentliche Adresse |
| leere Seite mit 403 | `TRUSTED_PROXY` passt nicht zur Adresse des nginx |
| 502 | Container startet noch oder läuft nicht: `docker compose logs --tail 50` |
| „Pocket ID ist gerade nicht erreichbar“ | Im LXC prüfen: `curl -I https://id.example.com` |
| Pocket ID: „Du hast keinen Zugriff auf diesen Dienst“ | Gruppe im Reiter **Zugriff** fehlt |
| Pocket ID meldet eine falsche Callback-URL | Sie muss genau `https://bank.example.com/oidc/callback` lauten |
