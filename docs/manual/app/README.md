# Mobile App

**English** · [Deutsch](README.de.md)

Quick guide for the **JustWeird Tracking Platform** app (Android 7.0 / API 24 and newer; iOS prepared). The system is currently under development and designed to keep hardware requirements low.

## Two Options

- **a) Hosted platform:** Use `https://tp.justweird.one` directly.
- **b) Self-hosted backend:** Host your own backend on standard shared web hosting ([Backend manual](../backend/README.md)).

## Installation & Setup

1. Install the signed Android APK (`app-android-vVERSION.apk`) from the releases. *(Uninstall the previous app once when switching from a debug build to a release-signed version.)*
2. On the start page, choose one of the two setup options:
   - **1-Click Setup (recommended):** `https://tp.justweird.one` is preselected by default (for a self-hosted backend, tap **Change server** and **Load server**). Enter your email address and password, accept the Terms of Service and Privacy Policy, and tap **Save** — account, device, and device token (`dvt_...`) are created automatically. For new registrations, a notice dialog reminds you to verify your email address (**Got it**); the app then opens **Settings** directly so you can grant permissions. Once you open the verification link in your email, you are signed in automatically in the **Backend** tab.
   - **Manual setup (*Start setup*):** Enter the server URL, generate a device token (`dvt_...`), copy it to the clipboard, and save; then manually register/sign in on the server, create a device, and paste the copied device token.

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
