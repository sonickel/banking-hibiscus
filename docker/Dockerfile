# syntax=docker/dockerfile:1.7
#
# Banking (nur lesend): Hibiscus Payment Server + MariaDB + Symfony-Web-App in EINEM Container.
# Baut mit Docker, Podman oder Kiri (normales Dockerfile, keine Sonderfunktionen).

############################
# Stufe 1: PHP-Abhängigkeiten
############################
FROM debian:trixie-slim AS composer
RUN apt-get update \
 && apt-get install -y --no-install-recommends ca-certificates git unzip \
      php8.4-cli php8.4-xml php8.4-mbstring php8.4-intl php8.4-mysql php8.4-zip php8.4-curl composer \
 && rm -rf /var/lib/apt/lists/*
ENV COMPOSER_ALLOW_SUPERUSER=1
WORKDIR /app
COPY app/composer.json app/composer.lock app/symfony.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist --no-interaction
COPY app/ ./
RUN composer dump-autoload --no-dev --classmap-authoritative \
 && APP_ENV=prod APP_SECRET=build-only DATABASE_URL="mysql://x:x@localhost/x?serverVersion=11.8.0-MariaDB" \
      HIBISCUS_DATABASE_URL="mysql://x:x@localhost/x?serverVersion=11.8.0-MariaDB" APP_ENCRYPTION_KEY=build-only BANKMODE_DIR=/run/bankmode BANKMODE_STATE_FILE=/run/bankmode-state/state \
      php bin/console asset-map:compile \
 && rm -rf var/cache var/log

############################
# Stufe 2: Laufzeit
############################
FROM debian:trixie-slim

ARG HIBISCUS_VERSION=2.12.2
# SHA-256 der offiziellen ZIP von willuhn.de, wird von scripts/hibiscus-download.sh in .env geschrieben.
ARG HIBISCUS_SHA256

ENV DEBIAN_FRONTEND=noninteractive \
    LANG=C.UTF-8 \
    TZ=Europe/Berlin \
    HIBISCUS_HOME=/opt/hibiscus-server \
    DATA_DIR=/data

RUN apt-get update \
 && apt-get install -y --no-install-recommends \
      ca-certificates tini supervisor unzip tzdata gnupg procps \
      mariadb-server mariadb-client \
      php8.4-fpm php8.4-cli php8.4-mysql php8.4-intl php8.4-xml php8.4-mbstring php8.4-opcache php8.4-curl \
      caddy \
      openjdk-21-jre-headless libgtk-3-0t64 libxtst6 fonts-dejavu-core \
      xvfb x11vnc openbox novnc python3-websockify \
 && rm -rf /var/lib/apt/lists/* \
 && useradd --system --create-home --home-dir /home/hibiscus --shell /usr/sbin/nologin --uid 1001 hibiscus

# Hibiscus Payment Server (offizielle ZIP, Prüfsumme muss stimmen)
COPY docker/hibiscus/hibiscus-server-${HIBISCUS_VERSION}.zip /tmp/hibiscus-server.zip
COPY docker/build/jar-strip.py /tmp/jar-strip.py
RUN test -n "${HIBISCUS_SHA256}" || { echo "HIBISCUS_SHA256 fehlt - bitte scripts/hibiscus-download.sh ausführen"; exit 1; } \
 && echo "${HIBISCUS_SHA256}  /tmp/hibiscus-server.zip" | sha256sum -c - \
 && unzip -q /tmp/hibiscus-server.zip -d /opt \
 && rm /tmp/hibiscus-server.zip \
 && test -f ${HIBISCUS_HOME}/jameica-linux64.jar \
 # Nur lesend: Die XML-RPC-Dienste für Überweisungen/Lastschriften/Adressen werden gar nicht erst registriert.
 && sed -i -E '/<service name="(address|sepa[a-z]+)"/d' ${HIBISCUS_HOME}/plugins/hibiscus.xmlrpc/plugin.xml \
 && ! grep -qE 'service name="sepa' ${HIBISCUS_HOME}/plugins/hibiscus.xmlrpc/plugin.xml \
 # Ebenso SOAP (hibiscus.soap bleibt installiert, weil hibiscus.server davon abhängt) und REST:
 # die Klassen für SEPA-Überweisungen/-Lastschriften werden aus den JARs entfernt. Konten/Umsätze bleiben.
 && python3 -I /tmp/jar-strip.py ${HIBISCUS_HOME}/plugins/hibiscus.soap/hibiscus.soap.jar \
      de/willuhn/jameica/hbci/soap/service/impl/Sepa de/willuhn/jameica/hbci/soap/service/impl/AbstractSepa \
 && python3 -I /tmp/jar-strip.py ${HIBISCUS_HOME}/plugins/hibiscus.server/hibiscus.server.jar \
      de/willuhn/jameica/hbci/payment/web/rest/UeberweisungBean \
 && rm /tmp/jar-strip.py \
 && chown -R root:root ${HIBISCUS_HOME} && chmod -R a+rX,go-w ${HIBISCUS_HOME}

# Vorgaben für Hibiscus (Zahlungs-Schnittstellen aus, nur localhost)
COPY docker/hibiscus/cfg/ ${HIBISCUS_HOME}/cfg/

# Zweite Programm-Ansicht für den Fenster-Modus: dieselben Dateien (Symlinks), aber nur das Plugin
# "hibiscus". Der Payment Server (hibiscus.server) ersetzt sonst die Dialoge durch seine
# nicht-interaktive Variante, dann fragt Hibiscus weder BLZ noch PIN noch TAN ab.
RUN mkdir -p /opt/hibiscus-gui/plugins \
 && for f in ${HIBISCUS_HOME}/*; do [ "$(basename "$f")" = plugins ] || ln -s "$f" /opt/hibiscus-gui/; done \
 && ln -s ${HIBISCUS_HOME}/plugins/hibiscus /opt/hibiscus-gui/plugins/hibiscus

# Dienste
COPY docker/supervisor/supervisord.conf /etc/supervisor/supervisord.conf
COPY docker/caddy/Caddyfile /etc/caddy/Caddyfile
COPY docker/mariadb/zz-banking.cnf /etc/mysql/mariadb.conf.d/zz-banking.cnf
COPY docker/php/zz-banking.ini /etc/php/8.4/fpm/conf.d/zz-banking.ini
COPY docker/php/zz-banking.ini /etc/php/8.4/cli/conf.d/zz-banking.ini
COPY docker/php/www.conf /etc/php/8.4/fpm/pool.d/www.conf
COPY docker/bin/ /usr/local/bin/
RUN chmod 0755 /usr/local/bin/* \
 && rm -f /etc/php/8.4/fpm/pool.d/www.conf.dpkg-dist

# Symfony-App
COPY --from=composer --chown=root:root /app /srv/app
RUN mkdir -p /srv/app/var && chown www-data:www-data /srv/app/var

VOLUME ["/data"]
EXPOSE 8443
HEALTHCHECK --interval=60s --timeout=5s --start-period=180s CMD /usr/local/bin/healthcheck
ENTRYPOINT ["/usr/bin/tini", "--", "/usr/local/bin/entrypoint"]
CMD ["/usr/bin/supervisord", "-c", "/etc/supervisor/supervisord.conf"]
