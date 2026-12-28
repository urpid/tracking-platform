# iOS-Pipeline (`tools/app/ios/`)

Getrennt von der Android-Pipeline (`tools/app/android/` → `releases/app/android/vVERSION/`) ist dieser Bereich für **Phase 2 (iOS / macOS / Codemagic)** vorgesehen:

- Geplante Einstiegspunkte:
  - `tools/app/ios/test.sh` (Dart-Tests + Xcode-/Swift-Tests auf macOS/CI)
  - `tools/app/ios/build.sh` → `releases/app/ios/vVERSION/app-ios-vVERSION.ipa` (eigene Versionsdatei `code/app/ios-release.json`, Tag `app-ios-vVERSION`, `release.json`, `SHA256SUMS`)
- Unter `code/app/ios/` sind `PRODUCT_BUNDLE_IDENTIFIER = justweird.trackingplatform` sowie die Standort-/Background-Modes in `Info.plist` bereits vorbereitet.
