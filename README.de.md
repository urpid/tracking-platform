# JustWeird Tracking Platform

[English](README.md) · **Deutsch** · **Gehostete Plattform:** [tp.justweird.one](https://tp.justweird.one)

![Track-Ansicht im Backend](screenshot-tracks.png)

Verwalte GPS-Tracker und zeige aufgezeichnete Fahrten auf einer Karte an — entweder über die optionale gehostete Plattform unter [https://tp.justweird.one](https://tp.justweird.one) (derzeit noch in der Entwicklungs-/Testphase) oder mit deinem selbst gehosteten Backend. Der USB-Flasher installiert die offizielle Firmware auf einem [LILYGO T-SIM7670G-S3 (H707, V1.1)](https://www.lilygo.cc/products/t-sim-7670g-s3). Die mobile App (Android ab Android 7.0 / API 24; iOS vorbereitet) verbindet dein Smartphone als GPS-Tracker und Web-Oberfläche mit dem von dir konfigurierten Backend.

## Anleitungen

- [Backend](docs/manual/backend/README.de.md)
- [Browser-/USB-Flasher](docs/manual/flasher/README.de.md)
- [Mobile App](docs/manual/app/README.de.md)
- [LILYGO T-SIM7670G-S3 (H707, V1.1)](docs/manual/tracker/h707/README.de.md)

## Installation

- **Backend:** Du kannst direkt die gehostete Instanz unter [https://tp.justweird.one](https://tp.justweird.one) nutzen oder selbst hosten: Lade das Backend-Vollpaket aus den Releases herunter und entpacke es in das Webverzeichnis. Öffne die URL des Webverzeichnisses im Browser (der Installer startet automatisch) und richte Datenbank, Tabellenpräfix und Betreiberkonto ein. Ein vorhandenes Backend lässt sich im Betreiberbereich unter **Systemupdate** mit dem Update-ZIP für seine installierte Ausgangsversion aktualisieren.
- **LILYGO T-SIM7670G-S3 (H707, V1.1):** Öffne den Link **USB-Flasher** in der Kopfzeile des Backends, verbinde den Tracker per USB und wähle die passende `.gtfw` aus dem Tracker-Release. Der bestätigte USB-Werksreset löscht den internen Flash und formatiert die eingelegte SD-Karte. Spätere Firmwareupdates über das Geräteportal oder Backend verwenden den OTA-Weg.
- **Android-App:** Installiere die signierte APK aus den Releases (ab Android 7.0 / API 24). Richte deine eigene Backend-URL oder optional die gehostete Plattform ([https://tp.justweird.one](https://tp.justweird.one)) zusammen mit dem zugehörigen Device-Token (`dvt_...`) ein. Standortdaten werden ausschließlich an das von dir konfigurierte Backend gesendet — bei Self-Hosting erfolgt keine Übermittlung an den App-Autor, bei Wahl der gehosteten Plattform ausschließlich an diese Instanz (keine Werbung, keine Analyse-SDKs).

## Entwicklung

Der PHP-Quellcode des Backends liegt in `code/backend/source/`, das Browserprogramm in `code/flasher/` und die Flutter-/Android-App in `code/app/`. Die API beschreibt [OpenAPI](code/backend/openapi/openapi.yaml).

- **Backend testen.** In `code/backend/` erst `composer install`, dann `vendor/bin/phpunit` ausführen. Die Datenbank-Integrationstests benötigen eine lokale MariaDB-Testdatenbank mit der Endung `_test` und eine Datei `tests/fixtures/config/database.php`, die ein PHP-Array mit `dsn`, `user` und `password` zurückgibt. Für Frontend-Entwicklung und Browsertests die Node-Abhängigkeiten mit `npm ci` installieren.
- **Backend packen.** In einem sauberen Git-Checkout vom Projektstamm `./tools/backend/build-full.sh` für das Vollpaket und `./tools/backend/build-update.sh QUELLE ZIEL` für ein Update aus archivierten Versionen aufrufen. Der Builder übernimmt die Flasher-Dateien in `assets/flasher/`. Er benötigt Git, Composer und PHP mit ZIP-Erweiterung.
- **Flasher testen.** In `code/flasher/` mit `npm test` testen. Zum Öffnen die lokale [index.html](code/flasher/source/index.html) im Browser laden. Das Flashen erfordert Web Serial.
- **Mobile App (`code/app/`).** Architektur- und Sicherheitsdetails stehen in [code/app/README.md](code/app/README.md). Im Ordner `code/app/` stehen direkt folgende Befehle zur Verfügung:
  - Analyse & Flutter-Tests: `flutter analyze` und `flutter test`
  - Native Android-Tests: `cd android && ./gradlew :app:testDebugUnitTest`
  - Release-APK bauen: `flutter build apk --release`

## Lizenzen und Datenschutz

Dieses Repository ist **Source-Available** (keine OSI-zertifizierte Open-Source-Lizenz). Eine kompakte Übersicht enthält [LICENSE.de.md](LICENSE.de.md). Die maßgeblichen deutschen Fassungen sowie die englischen Übersetzungen liegen unter `docs/license/`. Lizenzkontakt ist Manfred Kremser unter [app@justweird.one](mailto:app@justweird.one).

| Dokument | Deutsch (maßgeblich) | English |
| --- | --- | --- |
| Backend und Browser-Flasher | [Nutzungsbedingungen](docs/license/Backend-Flasher.de.md) | [Terms of use](docs/license/Backend-Flasher.en.md) |
| Mobile App (`code/app/`) | [Nutzungsbedingungen](docs/license/App.de.md) | [Terms of use](docs/license/App.en.md) |
| Datenschutz Mobile App | [Datenschutzhinweis](docs/license/Datenschutz-App.de.md) | [Privacy notice](docs/license/Datenschutz-App.en.md) |
| Tracker-Firmware (`.gtfw`) | [Nutzungsbedingungen](docs/license/Firmware.de.md) | [Terms of use](docs/license/Firmware.en.md) |
| Software- und Firmware-AGB | [AGB](docs/license/AGB.de.md) | [General terms and conditions](docs/license/AGB.en.md) |
| Externe Codebeiträge | [Beitragsvereinbarung](docs/license/CLA.de.md) | [Contributor agreement](docs/license/CLA.en.md) |

Weitere Hinweise: [Lizenzhinweis](docs/license/LICENSE-NOTICE.md) · [Drittlizenzen](docs/license/THIRD-PARTY-NOTICES.md)

---

**Die deutschen Fassungen sind maßgeblich (German versions prevail).**
