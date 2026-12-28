# JustWeird Tracking Platform – Datenschutzhinweis für die Mobile App

Deutsche Fassung · Version 1.0 · 27.12.2026

Projektkontakt (App-Entwicklung): Manfred Kremser · [app@justweird.one](mailto:app@justweird.one)

[Englische Übersetzung](Datenschutz-App.en.md)

## 1. Rollenverteilung (gehostete Plattform & Self-Hosting)

Die mobile App **JustWeird Tracking Platform** (`justweird.trackingplatform`) ist ein Client für eine vom Nutzer gewählte TrackingPlatform-Instanz.

- **Self-Hosting (eigenes Backend):** Wenn du deine eigene TrackingPlatform-Instanz betreibst, sendet die App keine Standort-, Konto-, Nutzungs- oder Telemetriedaten an Server von Manfred Kremser. Verantwortlich für die serverseitige Verarbeitung und Speicherung ist der Betreiber des konfigurierten Backends.
- **Optionale gehostete Plattform (`https://tp.justweird.one`):** Nur wenn du die gehostete Plattform `https://tp.justweird.one` ausdrücklich auswählst und konfigurierst, werden erfasste Standort-, Telemetrie- und Kontodaten an diese Instanz übermittelt.

## 2. Verarbeitete Daten

Die App verarbeitet folgende Daten ausschließlich zur Bereitstellung der gewählten Funktionen:

1. **Standortdaten (inkl. Hintergrundstandort):** Nur solange der **GPS-Tracker** vom Nutzer ausdrücklich eingeschaltet wurde (sowie optional bei aktiver Option *„Autostart nach Neustart“* nach einem Geräteneustart), erhebt die App GPS-/Standortdaten (Breitengrad, Längengrad, Zeitstempel, Genauigkeit/Bewegungsfilter-Metadaten) über einen sichtbaren Android-Vordergrunddienst (`FOREGROUND_SERVICE_LOCATION`) mit dauerhafter Benachrichtigung. Dies erfolgt auch dann, wenn die App geschlossen ist oder der Bildschirm ausgeschaltet ist.
2. **Gerätespannungs-, Signal- und Statusdaten:** Zur Übermittlung als Telemetrie (`telemetry.tracker_voltage`, `signal_dbm`, `gnss_fix`) liest der Tracking-Dienst den Akkuzustand über Android `BatteryManager` sowie – sofern verfügbar – die Mobilfunksignalstärke über Android `TelephonyManager` aus.
3. **Verbindungs- und Profildaten:**
   - Die konfigurierte Backend-URL sowie Erfassungs-, Upload-, Genauigkeits-, Warmup-, Autostart- und Spracheinstellungen werden lokal in `SharedPreferences` gespeichert.
   - Das Device-Token (`dvt_...`) wird getrennt und verschlüsselt über `flutter_secure_storage` im Android Keystore abgelegt.
   - Die eingebettete WebView speichert Session-Cookies lokal ausschließlich für die vom Nutzer aufgerufene Backend-URL.

## 3. Datenübermittlung, Offline-Puffer und Drittdienste

- **Ausschließlich das konfigurierte Backend:** Erfasste Positionen werden ausschließlich per HTTP/HTTPS an die vom Nutzer gewählte Backend-URL übermittelt (`https://tp.justweird.one` oder deine eigene Instanz; `POST <serverUrl>/index.php?route=api/v1/positions`). Bei aktivierter Befehlsabfrage werden zudem die zugehörigen Endpunkte desselben Backends aufgerufen (`api/v1/commands/poll` und `api/v1/commands/<id>/result`). Die Verwendung von `https://` wird dringend empfohlen.
- **Lokaler Offline-Puffer:** Ohne Verbindung zum Backend puffert die App erfasste Positionen lokal in einer SQLite-Warteschlange (maximal **60.000** Einträge). Bestätigte Positionen werden aus der lokalen Warteschlange gelöscht.
- **Keine Werbung, keine Analyse-SDKs:** Die App enthält keine Werbenetzwerke, keine Tracking-Pixel und keine Analyse- oder Crash-Reporting-SDKs.
- **Google Play-Dienste (Standortbestimmung):** Für den Standortabruf verwendet der Tracking-Dienst primär den `FusedLocationProviderClient` aus Google Play-Diensten (`com.google.android.gms:play-services-location`, Android-SDK-Lizenzvereinbarung von Google LLC). Auf Geräten ohne verfügbare Google Play-Dienste erfolgt automatisch ein Fallback auf den Android-Systemdienst `LocationManager`.

## 4. Hervorgehobener Hinweis zum Hintergrundstandort (`ACCESS_BACKGROUND_LOCATION`)

Diese App erfasst Standortdaten im Hintergrund, um den von dir aktivierten GPS-Tracker auch dann fortzuführen, wenn die App geschlossen ist oder nicht im Vordergrund angezeigt wird. Die erfassten Standortdaten werden ausschließlich in der lokalen Offline-Warteschlange zwischengespeichert und an das von dir konfigurierte TrackingPlatform-Backend gesendet. Ohne deine ausdrückliche Aktivierung des GPS-Trackers findet keine Hintergrund-Standorterfassung statt. Die App zeigt vor der Android-Berechtigungsabfrage einen entsprechenden Hinweisdialog an.

## 5. Deklarierte Android-Berechtigungen

| Berechtigung | Zweck |
| --- | --- |
| `ACCESS_FINE_LOCATION` | Genaue GPS-/Standortbestimmung bei aktivem Tracking |
| `ACCESS_COARSE_LOCATION` | Ungefähre Standortbestimmung (Systemvoraussetzung für genaue Standortabfrage) |
| `ACCESS_BACKGROUND_LOCATION` | Fortführung des aktivierten GPS-Trackers bei geschlossener App oder ausgeschaltetem Bildschirm |
| `FOREGROUND_SERVICE` / `FOREGROUND_SERVICE_LOCATION` | Sichtbarer Hintergrunddienst für fortlaufende Standorterfassung |
| `POST_NOTIFICATIONS` | Anzeige der dauerhaften Status-Benachrichtigung sowie einer Fortsetzen-Meldung nach Geräteneustart |
| `RECEIVE_BOOT_COMPLETED` | Optionaler Autostart/Hinweis nach Geräteneustart, falls Tracking zuvor aktiv war |
| `INTERNET` / `ACCESS_NETWORK_STATE` | Kommunikation mit dem konfigurierten Backend (API und WebView) sowie Erkennung des Verbindungsstatus |
| `WAKE_LOCK` | Kurzzeitiges Wachhalten des Geräts während aktiver Erfassung/Übertragung |

## 6. Widerruf, Kontrolle und Löschung

- **Tracking stoppen:** Jederzeit über den Schalter im Tab *GPS-Tracker* (beendet den Foreground Service sofort).
- **Berechtigungen entziehen:** Jederzeit in den Android-App-Einstellungen (Standortzugriff, Hintergrundstandort, Benachrichtigungen, Akku-Optimierung).
- **Lokale Daten löschen:** Über *Einstellungen → Zurücksetzen* (entfernt Server-Konfiguration und Device-Token) oder durch vollständige Deinstallation der App (löscht auch Offline-Queue und WebView-Cookies).
- **Serverseitige Daten löschen:** Im konfigurierten Backend durch den jeweiligen Betreiber.

## 7. Sprachfassung

Bei Abweichungen zwischen der deutschen Fassung und einer englischen Übersetzung ist die deutsche Fassung maßgeblich.
