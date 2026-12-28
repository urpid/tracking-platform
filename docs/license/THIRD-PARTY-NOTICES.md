# Third-Party Notices

## Backend runtime and distributed browser assets

The new backend copies the following upstream files without modifications. Paths in this table are relative to the uploaded server directory. Their original license files are included in every upload package.

| Component | Exact version | Upstream | Copyright | License and bundled file | Use |
| --- | --- | --- | --- | --- | --- |
| Composer autoloader | Generated with Composer 2.10.3 | https://github.com/composer/composer | Nils Adermann, Jordi Boggiano | MIT, `vendor/composer/LICENSE` | Local PHP class loading; no external PHP runtime packages |
| jQuery | 4.0.0 | https://github.com/jquery/jquery | OpenJS Foundation and other contributors | MIT, `assets/vendor/jquery/LICENSE.txt` | Browser enhancement |
| Leaflet | 1.9.4 | https://github.com/Leaflet/Leaflet | Volodymyr Agafonkin; CloudMade | BSD-2-Clause, `assets/vendor/leaflet/LICENSE` | Maps and position display |

Keep the copyright, permission, license and disclaimer text with redistributed copies. These permissive licenses grant rights to their respective components independently of the project's preliminary license notice; their license files govern redistribution.

OpenStreetMap tiles are requested over HTTPS from `tile.openstreetmap.org`; map controls display the OpenStreetMap contributor attribution and link to https://www.openstreetmap.org/copyright. Map data and tile-service terms remain separate from Leaflet's code license. No offline tile package or scraped tile dataset is included.

## Development dependencies

Development dependencies are excluded from `source/` and the upload archive.

| Component | Exact version | License | Use |
| --- | --- | --- | --- |
| PHP-CS-Fixer | 3.95.27 | MIT | PHP formatting |
| PHPStan | 2.3.1 | MIT | Static analysis |
| PHPUnit | 11.5.57 | BSD-3-Clause | Unit and MariaDB integration tests |
| Playwright Test | 1.64.1 | Apache-2.0 | Browser tests |
| ESLint | 10.12.0 | MIT | JavaScript analysis |
| Prettier | 3.9.10 | MIT | Browser-source formatting |

The repository records every direct and transitive dependency, exact version, upstream reference and declared license in `code/backend/dependency-inventory.json`, derived from `composer.lock`, `package-lock.json` and installed package metadata. The original license files remain in the installed development packages. No dependency is treated as incorporated project code merely because it was consulted during research.

## Adding or updating incorporated material

Update the locks, inventory and this notice when dependencies change. Record the upstream source, version or commit, copyright where stated, license, modifications, use and required redistribution notices. Preserve upstream licenses in copied assets and check their compatibility before adding them. A public download without an explicit license does not authorize reuse. Firmware dependencies have not been incorporated by this backend rebuild.

## Firmware configuration dependency

The subsequent H707 firmware work uses ArduinoJson **7.4.3**, pinned in `code/firmware/platformio.ini`. Upstream: [bblanchon/ArduinoJson, tag v7.4.3](https://github.com/bblanchon/ArduinoJson/tree/v7.4.3). Copyright © 2014–2026 Benoit BLANCHON, MIT. The unmodified license is preserved in `code/firmware/licenses/ArduinoJson-MIT.txt` and must accompany redistributed firmware packages. The library is not modified. It supplies bounded JSON parsing and serialization for internal configuration, with later API/package use planned.

Version 7.4.3 fixes the upstream numeric-conversion buffer overrun described in the [release notes](https://arduinojson.org/v7/revisions/). This records the version choice; it does not assert that every possible dependency vulnerability has been excluded.

Firmware host tests use the locally installed OpenSSL 3.6.5 (Apache-2.0) for test-only cryptographic adapters. OpenSSL is not linked into the ESP32 image. The existing Arduino-ESP32 framework package `3.20017.241212+sha.dcc1105b` declares LGPL-2.1-or-later in its package metadata; its bundled SDK/component licenses remain applicable and must be included in the final firmware distribution inventory.

The portal PIN implementation also uses the existing SDK's libsodium HMAC-SHA-256 and memory-wiping functions. The SDK reports `1.0.12-idf` in a manually maintained version header; that string alone does not establish its complete upstream revision. The corresponding official ESP-IDF v4.4.7 submodule is [libsodium `4f5e89fa84ce1d178a6765b8b46f2b6f91216677`](https://github.com/jedisct1/libsodium/tree/4f5e89fa84ce1d178a6765b8b46f2b6f91216677). Its ISC license is preserved in `code/firmware/licenses/libsodium-ISC.txt`. The installed framework identifies its SDK as `v4.4.7-dirty`; final distribution still requires reconciliation of the complete SDK component inventory. Host tests use the installed libsodium 1.0.22 and independently compare PBKDF2/HMAC results with OpenSSL; the embedded implementation also passes the fixed test vector on the board.

The real network-transaction recovery test imports the installed esptool 4.9.0 reset strategy (GPL-2.0-or-later) from PlatformIO's `tool-esptoolpy` package, including its bundled development dependencies. No esptool implementation is copied into the repository or linked into the firmware. The test invokes an ordinary USB reset and does not program eFuses.

The WLAN uploader also links the existing SDK's ESP-TLS, Mbed TLS and native root-CA bundle. No additional transport library or certificate data file is vendored into this repository. The SDK/component and certificate-bundle inventory must be reconciled before final firmware distribution; the existing framework license entry alone is not a substitute for that inventory.

## Firmware UART driver

Normal H707 builds incorporate the unmodified [ESP-IDF v5.5.5 UART driver](https://github.com/espressif/esp-idf/blob/v5.5.5/components/esp_driver_uart/src/uart.c), copyright 2015–2025 Espressif Systems (Shanghai) CO LTD, Apache-2.0. Source and original license are retained under `code/tracker/h707/vendor/esp-idf-uart-v5.5.5/`; its README records source/license SHA-256 values. The project enables the existing upstream IRAM configuration branch (`CONFIG_UART_ISR_IN_IRAM`) and relocates the installed SDK-5.5.5 UART HAL object's code/literal sections into the RAM mapping. This changes interrupt registration, internal-memory allocation and associated failure paths. The installed SDK archive is not modified. The pinned HAL object hash and symbol check (`check_uart_iram.py`) are documented in that README; historical SDK-4 findings and the SDK compatibility comparison remain documented in `dokumentation/firmware/UART-DIAGNOSE.md` and `dokumentation/firmware/SDK-KOMPATIBILITAET.md`. Include the Apache-2.0 license and source notices with redistributed copies.

## Mobile App (`code/app/`)

The Flutter/Android app (`justweird.trackingplatform`) incorporates the following direct runtime and development dependencies (pinned in `code/app/pubspec.lock` and `code/app/android/app/build.gradle.kts`).

### Runtime dependencies

| Component | Exact version | License | Use |
| --- | --- | --- | --- |
| Flutter SDK / Dart SDK | SDK toolchain | BSD-3-Clause | Cross-platform UI and runtime |
| `webview_flutter` | 4.14.1 | BSD-3-Clause | Embedded backend WebView |
| `flutter_secure_storage` | 11.2.0 | BSD-3-Clause | Encrypted device token storage (Android Keystore) |
| `shared_preferences` | 2.5.6 | BSD-3-Clause | Local profile and app settings |
| `cupertino_icons` | 1.0.9 | MIT | Icon assets |
| `androidx.core:core-ktx` | 1.15.0 | Apache-2.0 | Android core/compatibility helpers |
| `androidx.work:work-runtime-ktx` | 2.10.0 | Apache-2.0 | Android boot-resume background worker |
| `com.google.android.gms:play-services-location` | 21.3.0 | Android SDK License Agreement (Google LLC) | `FusedLocationProviderClient` location updates |
| Kotlin standard library / Android Gradle Plugin | Build toolchain | Apache-2.0 | Native Android service compilation |

### Development and test dependencies

| Component | Exact version | License | Use |
| --- | --- | --- | --- |
| `flutter_lints` | 6.0.0 | BSD-3-Clause | Dart static lint rules |
| `flutter_test` | SDK toolchain | BSD-3-Clause | Flutter unit and widget tests |
| `junit:junit` | 4.13.2 | EPL-1.0 | Kotlin/JVM unit tests |
| `org.json:json` | 20240303 | JSON License / Public Domain | JSON assertions in Kotlin unit tests |

In the app under *Settings → About → Show open-source licenses*, Flutter's `showLicensePage()` displays Flutter/Dart package licenses together with the native Android library entries registered in `code/app/lib/core/legal/app_legal_notices.dart`. Transitive Dart/Flutter and Gradle dependencies remain subject to their respective upstream licenses.
