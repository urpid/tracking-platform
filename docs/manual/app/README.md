# Mobile App

**English** · [Deutsch](README.de.md)

Quick guide for the **JustWeird Tracking Platform** app (Android 7.0 / API 24 and newer; iOS prepared). The system is currently under development and designed to keep hardware requirements low.

## Two Options

- **a) Hosted platform:** Use `https://tp.justweird.one` directly.
- **b) Self-hosted backend:** Host your own backend on standard shared web hosting ([Backend manual](../backend/README.md)).

## Installation & Setup

1. Install the signed Android APK (`app-android-vVERSION.apk`) from the releases. *(Uninstall the previous app once when switching from a debug build to a release-signed version.)*
2. On the start page, choose **Start setup** (or **Start setup (`https://tp.justweird.one`)**).
3. Enter the server URL, generate a device token (`dvt_...`), copy it to the clipboard, and save.
4. Manually register an account on the server and sign in.
5. Create a device on the server and paste the copied device token.

## Usage & Permissions

- **3 tabs:**
  - *Backend:* Embedded web interface of the configured server.
  - *GPS Tracker:* Start/stop, live status including signal strength, offline queue (up to 60,000 positions), and *Send now*.
  - *Settings:* Server URL, language (`System` / `English` / `Deutsch`), sampling interval (default: 2 s), upload settings, permissions, and re-open start page.
- **Background tracking:** Allow location (**Allow all the time**), notifications, and battery optimization exemption.
- **Privacy:** Location data is sent exclusively to the selected backend — no ads, no analytics SDKs.

## Screenshots

| GPS Tracker | Backend (Track View) |
| --- | --- |
| <img src="02-gps-tracker.png" alt="GPS Tracker tab" width="320"> | <img src="03-backend-track.png" alt="Embedded backend track view" width="320"> |
