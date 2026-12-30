# JustWeird Tracking Platform

**English** · [Deutsch](README.de.md) · **Hosted platform:** [tp.justweird.one](https://tp.justweird.one)

![Track view in the backend](screenshot-tracks.png)

Manage GPS trackers and view recorded trips on a map — either on the optional hosted platform at [https://tp.justweird.one](https://tp.justweird.one) (currently in development/testing) or with your own self-hosted backend. The USB flasher installs the official firmware on a [LILYGO T-SIM7670G-S3 (H707, V1.1)](https://www.lilygo.cc/products/t-sim-7670g-s3). The mobile app (Android 7.0 / API 24 and newer; iOS prepared) connects your smartphone as a GPS tracker and web interface to your configured backend.

## Manuals

- [Backend](docs/manual/backend/README.md)
- [Browser / USB Flasher](docs/manual/flasher/README.md)
- [Mobile App](docs/manual/app/README.md)
- [LILYGO T-SIM7670G-S3 (H707, V1.1)](docs/manual/tracker/h707/README.md)

## Installation

- **Backend:** You can use the hosted instance directly at [https://tp.justweird.one](https://tp.justweird.one) or self-host your own instance: download the full backend package from the releases and extract it into your web directory. Open the web directory URL in your browser (the installer starts automatically) and configure the database, table prefix, and operator account. An existing backend can be updated in the operator area under **System update** using the update ZIP matching the installed source version.
- **LILYGO T-SIM7670G-S3 (H707, V1.1):** Open the **USB Flasher** link in the backend header, connect the tracker via USB, and select the matching `.gtfw` from the tracker release. A confirmed USB factory reset erases internal flash and formats the inserted SD card. Subsequent firmware updates via the device portal or backend use OTA.
- **Android App:** Install the signed APK from the releases (Android 7.0 / API 24 and newer). Configure your own backend URL or the optional hosted platform ([https://tp.justweird.one](https://tp.justweird.one)) together with a matching device token (`dvt_...`). Location data is sent exclusively to the backend you configure — with self-hosting, no data is transmitted to the app author; with the hosted platform, transmission goes exclusively to that instance (no ads, no analytics SDKs).

## Development

The backend PHP source code lives in `code/backend/source/`, the browser flasher in `code/flasher/`, and the Flutter/Android app in `code/app/`. The HTTP API is described in [OpenAPI](code/backend/openapi/openapi.yaml).

- **Test the backend.** In `code/backend/`, run `composer install` followed by `vendor/bin/phpunit`. Database integration tests require a local MariaDB test database ending in `_test` and a `tests/fixtures/config/database.php` file returning a PHP array with `dsn`, `user`, and `password`. Install Node dependencies with `npm ci` for frontend development and browser tests.
- **Package the backend.** In a clean Git checkout from the repository root, run `./tools/backend/build-full.sh` for the full package and `./tools/backend/build-update.sh SOURCE TARGET` for an update from archived versions. The builder bundles the flasher files into `assets/flasher/`. Git, Composer, and PHP with the ZIP extension are required.
- **Test the flasher.** Run `npm test` in `code/flasher/`. To open it, load the local [index.html](code/flasher/source/index.html) in a browser. Flashing requires Web Serial.
- **Mobile app (`code/app/`).** Architecture and security details are documented in [code/app/README.md](code/app/README.md). The following commands are available directly inside `code/app/`:
  - Analysis & Flutter tests: `flutter analyze` and `flutter test`
  - Native Android tests: `cd android && ./gradlew :app:testDebugUnitTest`
  - Build release APK: `flutter build apk --release`

## Licenses and Privacy

This repository is **source-available** (not OSI-certified open source). A concise overview is available in [LICENSE.md](LICENSE.md). The authoritative German texts and English translations are located under `docs/license/`. License contact: Manfred Kremser ([app@justweird.one](mailto:app@justweird.one)).

| Document | German (authoritative) | English |
| --- | --- | --- |
| Backend and browser flasher | [Nutzungsbedingungen](docs/license/Backend-Flasher.de.md) | [Terms of use](docs/license/Backend-Flasher.en.md) |
| Mobile app (`code/app/`) | [Nutzungsbedingungen](docs/license/App.de.md) | [Terms of use](docs/license/App.en.md) |
| Mobile app privacy | [Datenschutzhinweis](docs/license/Datenschutz-App.de.md) | [Privacy notice](docs/license/Datenschutz-App.en.md) |
| Tracker firmware (`.gtfw`) | [Nutzungsbedingungen](docs/license/Firmware.de.md) | [Terms of use](docs/license/Firmware.en.md) |
| Software and firmware terms | [AGB](docs/license/AGB.de.md) | [General terms and conditions](docs/license/AGB.en.md) |
| External code contributions | [Beitragsvereinbarung](docs/license/CLA.de.md) | [Contributor agreement](docs/license/CLA.en.md) |

Additional notices: [LICENSE-NOTICE.md](docs/license/LICENSE-NOTICE.md) · [THIRD-PARTY-NOTICES.md](docs/license/THIRD-PARTY-NOTICES.md)

---

**German versions prevail**
