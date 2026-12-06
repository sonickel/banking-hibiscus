#!/bin/bash
# Legt die beiden Passwort-Dateien an (nur einmal nötig). Beide gut aufheben, z. B. im Passwort-Manager:
#  - secrets/jameica_master: schützt das Hibiscus-Wallet (Bank-PIN liegt dort verschlüsselt)
#  - secrets/backup_passphrase: entschlüsselt die Backups in OpenCloud
set -euo pipefail
cd "$(dirname "$0")/.."
umask 077
mkdir -p secrets
for name in jameica_master backup_passphrase; do
  if [ -s "secrets/$name" ]; then
    echo "secrets/$name existiert schon - bleibt unverändert."
  else
    read -r -s -p "Passwort für $name (leer = zufällig erzeugen): " pw; echo
    if [ -z "$pw" ]; then
      pw=$(tr -dc 'A-Za-z0-9' </dev/urandom | head -c 32)
      echo "Erzeugt. Bitte jetzt in den Passwort-Manager übernehmen: $pw"
    fi
    printf '%s' "$pw" >"secrets/$name"
  fi
done
chmod 600 secrets/*
