#!/usr/bin/env python3
"""jar-strip.py <jar> <präfix>...: entfernt alle Einträge, die mit einem der Präfixe beginnen.

Wird beim Image-Bau benutzt, um die Zahlungs-Funktionen (Überweisungen, Lastschriften) aus den
SOAP- und REST-Schnittstellen des Hibiscus Payment Servers zu entfernen. Bricht ab, wenn ein Präfix
nichts trifft (dann hat sich die Hibiscus-Version geändert und das muss jemand prüfen).
"""
import os
import sys
import zipfile

jar, prefixes = sys.argv[1], sys.argv[2:]
hits = {p: 0 for p in prefixes}
tmp = jar + ".tmp"
with zipfile.ZipFile(jar) as src, zipfile.ZipFile(tmp, "w", zipfile.ZIP_DEFLATED) as dst:
    for item in src.infolist():
        matched = [p for p in prefixes if item.filename.startswith(p)]
        if matched:
            for p in matched:
                hits[p] += 1
            continue
        dst.writestr(item, src.read(item.filename))
missing = [p for p, n in hits.items() if n == 0]
if missing:
    os.unlink(tmp)
    sys.exit(f"{jar}: nichts gefunden für {missing}")
os.replace(tmp, jar)
for p, n in hits.items():
    print(f"{jar}: {n} Einträge entfernt ({p})")
