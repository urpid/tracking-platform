# TrackingPlatform USB-Flasher

**Durchsuchen** / **Browse** öffnet eine lokale H707-Datei im GTFW-Format 3.
Im Abschnitt **Ersteinrichtung** / **Initial setup** werden vor dem Flashen
Administrator-PIN (8–32 Ziffern, mit Wiederholung), eigener AP-WLAN-Schlüssel
(8–63 UTF-8-Bytes, nicht `00000000`, mit Wiederholung) sowie optional ein lokales
WLAN (Name + Passwort) erfasst. Die oben gewählte Sprache (Standard: `en` mit
Browser-Erkennung) wird ebenfalls auf dem Tracker gespeichert.

**Flash** prüft zuerst die Eingaben, öffnet die USB-Auswahl und fragt einmal
nach der Löschbestätigung. Auf fabrikleeren und bereits eingerichteten Geräten
wird der gesamte interne 16-MB-Flash gelöscht. Bootloader, Partitionstabelle,
OTA-Startdaten, Anwendung und ICU-Daten werden aus derselben Datei geschrieben
und am Gerät geprüft.

Nach dem Neustart sendet der Flasher die Ersteinrichtungsdaten exakt einmal über
das V2-Protokoll (`USB_FACTORY_READY_V2` → `USB_FACTORY_INSTALL_V2 <json>`).
Der H707 validiert alle Felder vor dem Formatieren, initialisiert seinen
Konfigurationsspeicher, speichert die Zugangsdaten, formatiert eine eingelegte
SD-Karte als FAT und meldet `USB_FACTORY_SD_V2`, `PORTAL_AP_SSID:`,
`PORTAL_ADDRESS:` und `PORTAL_READY`. Geheimnisse werden weder seriell noch in
Flasher-Statusmeldungen ausgegeben; die Eingabefelder werden nach Abschluss und
beim Verlassen der Seite geleert.

Bei einem konfigurierten lokalen WLAN wartet der Flasher nach `PORTAL_READY`
kurz auf die `STA=`-IP-Adresse (ohne Fehler, falls der Router erst später
antwortet) und zeigt AP-SSID sowie Portaladresse(n) direkt an.

Ohne erkannte Karte wird die Einrichtung abgeschlossen. Der Formatierauftrag
gilt nur für diese USB-Verbindung und wird nirgendwo gespeichert. Eine später
eingelegte Karte wird beim Start nicht formatiert. Die Karte während der
Installation im Gerät lassen. Bei einem Formatierfehler, einem USB-Abbruch oder
fehlender Bestätigung zeigt der Flasher den Fehler an.

Bei einer Neuinstallation per USB-Flasher erfolgt die Ersteinrichtung direkt über das V2-Protokoll im Flasher (keine Abwärtskompatibilität zu `USB_FACTORY_INSTALL_V1`). Nach einem Factory Reset am Gerät bleibt die lokale Ersteinrichtung weiterhin über das H707-Portal möglich.

## Lokal starten und prüfen

`source/index.html` kann direkt per Doppelklick geöffnet werden. Die Dateiauswahl
erfolgt nativ, auch wenn der Browser für die geöffnete Adresse keinen
USB-Zugriff gewährt. Für den Schreibvorgang müssen Web Serial und die
SHA-256-Prüfung im Browser verfügbar sein.

Alternativ startet im Verzeichnis `code/flasher` `npm run serve` den lokalen HTTP-Server auf `0.0.0.0:8787` (lokal erreichbar unter `http://127.0.0.1:8787/`). `./scripts/test.sh` führt die Tests mit simuliertem Flash aus.

## Bibliotheken und Protokollkorrekturen

- `esptool-js` 0.7.1 und `spark-md5` 3.0.2 liegen lokal unter `source/assets/vendor/`.
- Verbose Serial-Tracing ist ausgeschaltet, damit Flashinhalte nicht im
  Konsolen-/Speichertrace landen und große Sicherungen keinen unbeschränkten Trace erzeugen.
- `readFlash()` von esptool-js 0.7.1 liest den abschließenden 16-Byte-MD5-Rahmen
  nicht selbst. `readVerified()` konsumiert und prüft ihn für jeden 64-KiB-Block,
  bevor der nächste Befehl gesendet wird. Fehler beenden die Verbindung.
- ESP32-S3 erbt in 0.7.1 die ESP32-Revisionsmethode mit anderen Registeradressen.
  Der Adapter verwendet die S3-Major-/Minor-Leser, bildet `major*100+minor` und
  setzt diese Methode an der verbundenen Chipinstanz auch für `runStub()` ein.
- `after('hard_reset')` in esptool-js 0.7.1 gibt RTS frei. Der Flasher ermittelt
  den USB-Modus vor dem Reset und setzt RTS aktiv, bevor die Bibliothek es
  nach ihrer vorgesehenen Haltezeit wieder freigibt.
- `writeFlash()` bekommt immer `calculateMD5Hash`. Erst der erfolgreiche
  Geräte-MD5-Vergleich erlaubt eine Erfolgsmeldung. Alle Headeroptionen stehen auf
  `keep`; vollständige Sicherungen werden nicht durch Headerpatching verändert.

Quellen: [esptool-js](https://github.com/espressif/esptool-js),
[Espressif-Serial-Protokoll](https://docs.espressif.com/projects/esptool/en/latest/esp32s3/advanced-topics/serial-protocol.html),
[OTA-Datenpartition](https://docs.espressif.com/projects/esp-idf/en/latest/esp32s3/api-reference/system/ota.html).
