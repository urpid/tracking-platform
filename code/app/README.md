# JustWeird Tracking Platform — Mobile App (`code/app/`)

Android-first Flutter/Dart-App (iOS/Codemagic-ready vorbereitet) für die **TrackingPlatform**.

## Identität & Architektur

- **App-ID (`applicationId` / Bundle-ID):** `justweird.trackingplatform`
- **Launcher-Name:** `Tracking Platform`
- **Plattformen:** Android (`minSdk 24`, `compileSdk 36`, `targetSdk 36`) in Phase 1; iOS (`Info.plist` & `PRODUCT_BUNDLE_IDENTIFIER`) vorbereitet für Phase 2.
- **3-Tab-Struktur in Flutter (`lib/`):**
  1. **Backend:** Eingebettete `WebView` (`webview_flutter`) mit persistentem Cookie-Store.
  2. **GPS-Tracker:** Ein/Aus-Steuerung, Live-Fix-/Genauigkeits-/Spannungs-Anzeige, Offline-Warteschlange und manueller „Jetzt senden“-Flush.
  3. **Einstellungen:** Server-Verbindung (gehostete Plattform oder Self-Hosting), `dvt_`-Device-Token im Android Keystore (`flutter_secure_storage`), Sprachwahl, Filter-/Autostart-Parameter, geführter Android-Berechtigungscheck und Startseite.
- **Nativer Android-Kotlin-Tracking-Dienst (`android/app/src/main/kotlin/justweird/trackingplatform/`):**
  - `TrackingForegroundService` (`foregroundServiceType="location"`) mit `FusedLocationProviderClient` + `LocationManager`-Fallback, `BatteryManager`-Spannungsmessung und `CellularSignalMonitor` (`TelephonyManager`, Mobilfunksignalstärke in dBm).
  - `PositionFilter` (Stale-Fix-Erkennung über `elapsedRealtimeNanos`, Kaltstart-Warmup-/Cluster-Gate, Genauigkeitsgrenze, Mindestintervall und Mindestdistanz).
  - `TrackingQueueDatabase` (SQLite-Offline-Queue bis 60.000 Positionen) & `PositionUploader` (`POST <serverUrl>/index.php?route=api/v1/positions` mit `200`/`409`/`413`/`429`/`401`/`403`/`5xx`-Vertragsbehandlung).
  - `BootResumeReceiver` + `BootResumeWorker` (`WorkManager`): Android-15-sicherer Autostart nach Reboot mit `ForegroundServiceStartNotAllowedException`-Schutz und pausierter Benachrichtigung zum Fortsetzen.

## Tests & Release-Build (Plattform-getrennt)

Empfohlen über die Projekt-Skripte vom Repository-Root aus (Android und perspektivisch iOS sind sauber getrennt):

```sh
# Vollständige Android-App-Testsuite (Flutter analyze/test, Kotlin JVM-Tests, Pipeline-Tests)
./tools/app/android/test.sh

# Offizielles Android-Release nach releases/app/android/vVERSION/ bauen
# (liest version & build_number aus code/app/android-release.json)
./tools/app/android/build.sh
```

- **Optionale Release-Signatur (in `private(no-git)/`, von Git ignoriert):** Liegt unter `private(no-git)/android-signing/android-keystore.properties` (oder `$TRACKING_ANDROID_KEYSTORE_PROPERTIES`) eine gültige Keystore-Konfiguration (`storeFile`, `storePassword`, `keyAlias`, `keyPassword`), signiert Gradle das Release damit; sonst greift der Debug-Fallback.
- **iOS (Phase 2 / Codemagic):** Eigener Pipeline-Bereich unter `tools/app/ios/` → `releases/app/ios/vVERSION/`.

Direkte Einzelbefehle für die lokale Entwicklung unter `code/app/`:

```sh
cd code/app
flutter analyze
flutter test

cd android
JAVA_HOME=/opt/android-studio/jbr ./gradlew :app:testDebugUnitTest
```

## Datenschutz & Sicherheit

- Keine Speicherung von Klartext-Tokens in `SharedPreferences` (getrennt über `flutter_secure_storage` / Android Keystore AES-GCM).
- Keine Protokollierung von Tokens, `Authorization`-Headern, Session-Cookies oder Rohkoordinaten (`lat`/`lon`).
- Kommunikation erfolgt ausschließlich über das OS-Default-Netzwerk an die im aktiven Server-Profil konfigurierte URL.
- Vor der Android-Anfrage für `ACCESS_BACKGROUND_LOCATION` zeigt die App einen hervorgehobenen Hinweisdialog (Prominent Disclosure, DE/EN).

## Lizenzen & Rechtliches

- **Nutzungsbedingungen (Source-Available):** [App.de.md](../../docs/license/App.de.md) · [App.en.md](../../docs/license/App.en.md)
- **Datenschutz & Hintergrundstandort:** [Datenschutz-App.de.md](../../docs/license/Datenschutz-App.de.md) · [Datenschutz-App.en.md](../../docs/license/Datenschutz-App.en.md)
- **AGB:** [AGB.de.md](../../docs/license/AGB.de.md) · [AGB.en.md](../../docs/license/AGB.en.md)
- **Drittlizenzen:** [THIRD-PARTY-NOTICES.md](../../docs/license/THIRD-PARTY-NOTICES.md)
  *(Im privaten Entwicklungsrepository liegen diese Dateien unter `dokumentation/datenschutz-recht/lizenzen/1.0/`.)*
- **In-App-Ansichten:** Unter *Einstellungen → Über JustWeird Tracking Platform* sind Nutzungsbedingungen, Datenschutzhinweis sowie Open-Source-Lizenzen (`showLicensePage()`, inkl. nativer Android-Abhängigkeiten über `lib/core/legal/app_legal_notices.dart`) direkt abrufbar.
