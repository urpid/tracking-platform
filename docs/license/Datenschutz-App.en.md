# JustWeird Tracking Platform – Privacy Notice for the Mobile App

English translation · Version 1.0 · 27 December 2026

Project contact (app development): Manfred Kremser · [app@justweird.one](mailto:app@justweird.one)

[Authoritative German version](Datenschutz-App.de.md)

## 1. Roles (hosted platform & self-hosting)

The **JustWeird Tracking Platform** mobile app (`justweird.trackingplatform`) is a client for the TrackingPlatform instance chosen by the user.

- **Self-hosting (your own backend):** If you run your own TrackingPlatform instance, the app does not send location, account, usage, or telemetry data to servers operated by Manfred Kremser. The operator of the configured backend is responsible for server-side data processing and storage.
- **Optional hosted platform (`https://tp.justweird.one`):** Only if you explicitly choose and configure the hosted platform `https://tp.justweird.one` are collected location, telemetry, and account data transmitted to that instance.

## 2. Data processed

The app processes the following data solely to provide the features chosen by the user:

1. **Location data (including background location):** Only while the **GPS tracker** is explicitly enabled by the user (and optionally after a device reboot when *“Auto-start after reboot”* is enabled), the app collects GPS/location data (latitude, longitude, timestamp, accuracy/motion-filter metadata) via a visible Android foreground service (`FOREGROUND_SERVICE_LOCATION`) with a persistent notification. This continues when the app is closed or the screen is off.
2. **Device voltage, signal, and status data:** For telemetry (`telemetry.tracker_voltage`, `signal_dbm`, `gnss_fix`), the tracking service reads battery state via Android `BatteryManager` and, where available, cellular signal strength via Android `TelephonyManager`.
3. **Connection and profile data:**
   - The configured backend URL and sample, upload, accuracy, warmup, auto-start, and language settings are stored locally in `SharedPreferences`.
   - The device token (`dvt_...`) is stored separately and encrypted in the Android Keystore via `flutter_secure_storage`.
   - The embedded WebView stores session cookies locally exclusively for the backend URL opened by the user.

## 3. Data transmission, offline buffer, and third-party services

- **Your configured backend only:** Collected positions are transmitted exclusively via HTTP/HTTPS to the backend URL chosen by the user (`https://tp.justweird.one` or your own instance; `POST <serverUrl>/index.php?route=api/v1/positions`). When command polling is active, the corresponding endpoints on the same backend are called (`api/v1/commands/poll` and `api/v1/commands/<id>/result`). Using `https://` is strongly recommended.
- **Local offline buffer:** When offline, positions are buffered locally in an SQLite queue (up to **60,000** entries). Acknowledged positions are deleted from the local queue.
- **No ads, no analytics SDKs:** The app contains no advertising networks, tracking pixels, analytics SDKs, or crash-reporting SDKs.
- **Google Play services (location provider):** For location updates, the tracking service primarily uses `FusedLocationProviderClient` from Google Play services (`com.google.android.gms:play-services-location`, Android SDK License Agreement, Google LLC). On devices without Google Play services, it automatically falls back to Android’s `LocationManager`.

## 4. Prominent disclosure for background location (`ACCESS_BACKGROUND_LOCATION`)

This app collects location data in the background to keep the GPS tracker you enabled running even when the app is closed or not in use. Collected location data is only buffered locally in the offline queue and sent exclusively to the TrackingPlatform backend you configured. No background location tracking takes place unless you explicitly enable the GPS tracker. The app displays a corresponding disclosure dialog before requesting the Android permission.

## 5. Declared Android permissions

| Permission | Purpose |
| --- | --- |
| `ACCESS_FINE_LOCATION` | Precise GPS/location tracking while active |
| `ACCESS_COARSE_LOCATION` | Approximate location (system requirement alongside precise location) |
| `ACCESS_BACKGROUND_LOCATION` | Continuing an enabled GPS tracker when the app is closed or the screen is off |
| `FOREGROUND_SERVICE` / `FOREGROUND_SERVICE_LOCATION` | Visible background service for continuous location tracking |
| `POST_NOTIFICATIONS` | Persistent status notification and resume prompt after device reboot |
| `RECEIVE_BOOT_COMPLETED` | Optional auto-resume/prompt after reboot if tracking was active |
| `INTERNET` / `ACCESS_NETWORK_STATE` | Communication with the configured backend (API and WebView) and connectivity checks |
| `WAKE_LOCK` | Brief wake locks during active location capture/upload |

## 6. Revocation, control, and deletion

- **Stop tracking:** At any time using the toggle on the *GPS Tracker* tab (stops the foreground service immediately).
- **Revoke permissions:** At any time in Android app settings (location, background location, notifications, battery optimization).
- **Delete local data:** Via *Settings → Reset* (removes server configuration and device token) or by uninstalling the app (also deletes the offline queue and WebView cookies).
- **Delete server-side data:** Managed in your configured backend by its operator.

## 7. Language

If the German version and the English translation differ, the German version prevails.
