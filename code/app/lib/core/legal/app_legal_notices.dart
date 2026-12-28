import 'package:flutter/foundation.dart';

bool _nativeLicensesRegistered = false;

/// Registriert native Android-Abhängigkeiten sowie den eigenen Projekt-Lizenzhinweis
/// in Flutters [LicenseRegistry], damit sie unter `showLicensePage()` erscheinen.
///
/// Der Aufruf ist idempotent.
void registerAppNativeLicenses() {
  if (_nativeLicensesRegistered) return;
  _nativeLicensesRegistered = true;

  LicenseRegistry.addLicense(() async* {
    yield const LicenseEntryWithLineBreaks(
      <String>['JustWeird Tracking Platform Mobile App (Version 1.0)'],
      'Licensor: Manfred Kremser · Contact: app@justweird.one\n'
      '\n'
      'Source-Available Terms of Use (App.de.md / App.en.md, German version prevails):\n'
      '- Free for private, noncommercial use, modification, and compilation from source.\n'
      '- Public distribution of modified versions requires a distinct product name, app icon,\n'
      '  application/bundle ID (different from justweird.trackingplatform), attribution, and\n'
      '  complete readable source code for the distributed version.\n'
      '- Commercial, organizational, or public app-store use requires prior agreement.\n'
      '- Supplementary General Terms and Conditions (AGB.de.md / AGB.en.md) apply.',
    );
    yield const LicenseEntryWithLineBreaks(
      <String>['androidx.core:core-ktx (1.15.0)'],
      'Copyright (C) The Android Open Source Project\n'
      '\n'
      'Licensed under the Apache License, Version 2.0 (the "License"); '
      'you may not use this file except in compliance with the License. '
      'You may obtain a copy of the License at:\n'
      'https://www.apache.org/licenses/LICENSE-2.0\n'
      '\n'
      'Unless required by applicable law or agreed to in writing, software '
      'distributed under the License is distributed on an "AS IS" BASIS, '
      'WITHOUT WARRANTIES OR CONDITIONS OF ANY KIND, either express or implied.',
    );
    yield const LicenseEntryWithLineBreaks(
      <String>['androidx.work:work-runtime-ktx (2.10.0)'],
      'Copyright (C) The Android Open Source Project\n'
      '\n'
      'Licensed under the Apache License, Version 2.0 (the "License"); '
      'you may not use this file except in compliance with the License. '
      'You may obtain a copy of the License at:\n'
      'https://www.apache.org/licenses/LICENSE-2.0\n'
      '\n'
      'Unless required by applicable law or agreed to in writing, software '
      'distributed under the License is distributed on an "AS IS" BASIS, '
      'WITHOUT WARRANTIES OR CONDITIONS OF ANY KIND, either express or implied.',
    );
    yield const LicenseEntryWithLineBreaks(
      <String>['com.google.android.gms:play-services-location (21.3.0)'],
      'Google Play services — Location library\n'
      'Copyright Google LLC\n'
      '\n'
      'Subject to the Android Software Development Kit License Agreement:\n'
      'https://developer.android.com/studio/terms\n'
      '\n'
      'Used for FusedLocationProviderClient location updates with automatic '
      'fallback to the Android LocationManager on devices without Google Play services.',
    );
  });
}
