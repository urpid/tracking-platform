# Browser-/USB-Flasher

[English](README.md) · **Deutsch**

Browser-Werkzeug zum erstmaligen USB-Flashen und vollständigen Zurücksetzen eines **H707**-Trackers inkl. direkter Ersteinrichtung (V2-Protokoll).

## Voraussetzungen

- Chromium-basierter Browser mit **Web Serial**
- USB-Datenkabel zum H707
- `.gtfw`-Datei aus den Tracker-Releases
- Eingelegte SD-Karte im H707 (wird während der Installation formatiert)

## Flasher öffnen

- Über ein installiertes Backend: Link **USB-Flasher** in der Kopfzeile (`assets/flasher/`, öffnet in einem neuen Tab).
- Lokal aus dem Repository: `code/flasher/source/index.html` im Browser öffnen.

## Erstinstallation per USB

1. Im Flasher die passende **`.gtfw`-Datei** auswählen.
2. **Ersteinrichtung** ausfüllen: Sprache oben wählen (Standard: Englisch mit Browser-Erkennung), Admin-PIN (8–32 Ziffern), eigenes AP-Passwort (8–63 Zeichen, nicht `00000000`) sowie optional ein lokales WLAN (Name + Passwort).
3. H707 per USB verbinden, **Flash** klicken, seriellen Port wählen und die Löschbestätigung abgeben.
4. Vorgang nicht unterbrechen, bis Abschluss gemeldet wird. Der Flasher schreibt Bootloader, Partitionen, Firmware und ICU-Daten, überträgt die Ersteinrichtung per V2, formatiert die eingelegte SD-Karte und zeigt AP-SSID sowie Portal-Adresse(n) an.

## Wichtige Hinweise

- Ein USB-Flash löscht den gesamten internen Flash und formatiert die eingelegte SD-Karte.
- Alle eingegebenen Zugangsdaten werden nach Abschluss und beim Verlassen der Seite geleert.
- Reguläre Firmware-Updates erfolgen später per **OTA** über das Geräteportal oder das Backend — nicht per USB. Weiter mit [Tracker H707](../tracker/h707/README.de.md).

## Screenshots

![Browser-/USB-Flasher](screenshot.png)
