# Hibiscus Payment Server

Hier legt `scripts/hibiscus-download.sh` die offizielle ZIP von willuhn.de ab
(`hibiscus-server-<version>.zip`, nicht im Git). Die SHA-256-Prüfsumme landet in `.env`
und wird beim Bauen geprüft.

`cfg/` enthält die Vorgaben, die bei jedem Start zusätzlich ins Arbeitsverzeichnis
geschrieben werden: XML-RPC nur auf 127.0.0.1, alle Zahlungs-Schnittstellen abgeschaltet.
