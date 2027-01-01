# LILYGO T-SIM7670G-S3 (H707, V1.1)

[English](README.md) · **Deutsch**

Kurzanleitung für Erstinstallation, lokales Portal, Betrieb und Werksreset des **[LILYGO T-SIM7670G-S3 (H707, V1.1)](https://www.lilygo.cc/products/t-sim-7670g-s3)**-Trackers.

## Voraussetzungen

- LILYGO T-SIM7670G-S3 (H707, V1.1 – Platinenrevision `T-SIM7672G V1.1`, nicht die `H802`-Standard-Serie) mit GNSS-Antenne (für Mobilfunk zusätzlich LTE-Antenne und SIM-Karte)
- Eingelegte microSD-Karte
- USB-Datenkabel und passende `.gtfw`-Datei aus den Tracker-Releases

## Erstinstallation & Einrichtung

1. Antennen, SD-Karte und optional die SIM-Karte einsetzen.
2. Firmware und Ersteinrichtung (Sprache, Admin-PIN, eigenes AP-Passwort, optional lokales WLAN) über den [Browser-/USB-Flasher](../../flasher/README.de.md) aufspielen.
3. Lokales Geräteportal öffnen: über das lokale WLAN (DHCP-Hostname `esp32s3-XXXXXX`) oder den eigenen Access Point `Tracking-H707-xxxxxx` unter `http://192.168.4.1`.
4. Mit Admin-PIN anmelden, Backend-URL eintragen, Device-Token (`dvt_...`) kopieren und speichern; optional SIM/APN und bevorzugten Transport (`SIM` Standard oder `WLAN`) einstellen.
5. Im [Backend](../../backend/README.de.md) ein Gerät anlegen und das Device-Token eintragen.
6. **Erstkalibrierung im Freien:** Den Tracker nach einer Neuinstallation oder einem Factory Reset kurz ins Freie mit freier Sicht zum Himmel bringen, bis **10 gute GNSS-Positionen** empfangen wurden (nach dem ersten Fix meist wenige Sekunden). Bis dahin wird Indoor-Drift unterdrückt und es werden keine regulären Positionen hochgeladen, während die Lernhistorie bereits aufgebaut wird. Der Fortschritt steht im lokalen Portal unter **Erstkalibrierung** (manueller Kontakt per 5× BOOT funktioniert auch drinnen).

## BOOT-Taste & Betrieb

- **1× kurz drücken:** Öffnet das lokale Portal-/AP-Fenster für 5 Minuten.
- **5× kurz innerhalb von 5 s:** Löst einen sofortigen manuellen Backend-Kontakt aus.
- **Sleep & Puffer:** 5 Minuten nach der letzten Portal-Interaktion schließt sich der AP automatisch; bei Stillstand wechselt der Tracker in den Sleep. Ohne Verbindung werden Positionen auf der SD-Karte gepuffert.

## Updates & Factory Reset

- **Firmware-Updates:** Reguläre Updates erfolgen per **OTA** über das lokale Portal oder das Backend.
- **Factory Reset am Gerät:** BOOT-Taste mindestens **10 s** halten → loslassen → innerhalb von **5 s** erneut mindestens **2 s** halten und loslassen. Löscht Konfiguration, NVS, Coredump und Modem-APN und formatiert die eingelegte SD-Karte (Firmware bleibt erhalten). Danach ist die Ersteinrichtung wieder über `Tracking-H707-xxxxxx` (Standard-Passwort `00000000`, `http://192.168.4.1`) erreichbar.

## Gehäuse (CAD)

Die passende 3D-Gehäusezeichnung für den LILYGO T-SIM7670G-S3 (H707, V1.1) liegt im [SolidCraft](https://solidcraft.io)-Format (`.sc`) im Repository:

- [H707-Gehaeuse-P01.sc](../../../../hardware/cad/H707-Gehaeuse-P01.sc)

## Screenshots

### Übersicht & Verbindung

![Übersicht & Verbindung](01-portal-overview-connection.png)

### Gerätestatus

![Gerätestatus](02-portal-device-status.png)

### Diagnoseprotokoll

![Diagnoseprotokoll](03-portal-diagnostic-log.png)

### Neustarts und Überwachung

![Neustarts und Überwachung](04-portal-restarts-monitoring.png)

### Backend und Aufzeichnung

![Backend und Aufzeichnung](05-portal-backend-recording.png)

### Gespeichertes WLAN

![Gespeichertes WLAN](06-portal-wifi.png)

### Eigener Access Point

![Eigener Access Point](07-portal-access-point.png)

### SIM und Mobilfunk

![SIM und Mobilfunk](08-portal-sim-cellular.png)

### Anbieterdaten aktualisieren

![Anbieterdaten aktualisieren](09-portal-carrier-data.png)

### Firmware installieren

![Firmware installieren](10-portal-firmware.png)

### Device Token

![Device Token](11-portal-device-token.png)

### Administrator-PIN ändern

![Administrator-PIN ändern](12-portal-change-pin.png)

### Factory Reset am Gerät

![Factory Reset am Gerät](13-portal-factory-reset.png)
