#!/bin/bash
# Lädt den offiziellen Hibiscus Payment Server von willuhn.de und trägt die SHA-256-Prüfsumme in .env ein.
# Beim Bauen prüft das Dockerfile genau diese Prüfsumme.
set -euo pipefail
cd "$(dirname "$0")/.."
[ -f .env ] || cp .env.example .env
VERSION=$(grep -E '^HIBISCUS_VERSION=' .env | cut -d= -f2)
VERSION=${1:-${VERSION:-2.12.2}}
FILE="docker/hibiscus/hibiscus-server-${VERSION}.zip"
URL="https://www.willuhn.de/products/hibiscus-server/releases/hibiscus-server-${VERSION}.zip"

if [ ! -f "$FILE" ]; then
  echo "Lade $URL"
  curl -fL --proto '=https' --tlsv1.2 -o "$FILE.part" "$URL"
  mv "$FILE.part" "$FILE"
fi
unzip -tq "$FILE" >/dev/null
SUM=$(sha256sum "$FILE" | cut -d' ' -f1)
echo "SHA-256: $SUM"
sed -i -E "s/^HIBISCUS_VERSION=.*/HIBISCUS_VERSION=${VERSION}/; s/^HIBISCUS_SHA256=.*/HIBISCUS_SHA256=${SUM}/" .env
echo "In .env eingetragen. Prüfsumme bei Bedarf mit der Angabe auf willuhn.de vergleichen."
