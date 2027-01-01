import 'package:flutter/widgets.dart';

import '../models/server_profile.dart';

/// Benutzerauswahl für die App-Oberflächensprache.
enum AppLanguage {
  system('system'),
  de('de'),
  en('en');

  final String storageKey;

  const AppLanguage(this.storageKey);

  static AppLanguage fromStorageKey(String? raw) {
    final normalized = raw?.trim().toLowerCase();
    return switch (normalized) {
      'de' => AppLanguage.de,
      'en' => AppLanguage.en,
      _ => AppLanguage.system,
    };
  }
}

/// Lokalisierte Oberflächentexte (Deutsch / Englisch) für die TrackingPlatform-App.
class AppStrings {
  final String languageCode;

  const AppStrings._(this.languageCode);

  factory AppStrings.de() => const AppStrings._('de');

  factory AppStrings.en() => const AppStrings._('en');

  factory AppStrings.resolve(AppLanguage preference, Locale? systemLocale) {
    return AppStrings.resolveLocales(
      preference,
      systemLocale == null ? const <Locale>[] : <Locale>[systemLocale],
    );
  }

  factory AppStrings.resolveLocales(
    AppLanguage preference,
    List<Locale> systemLocales,
  ) {
    if (preference == AppLanguage.de) return AppStrings.de();
    if (preference == AppLanguage.en) return AppStrings.en();
    for (final locale in systemLocales) {
      final code = locale.languageCode.toLowerCase();
      if (code == 'de') return AppStrings.de();
      if (code == 'en') return AppStrings.en();
    }
    return AppStrings.en();
  }

  bool get isGerman => languageCode == 'de';

  // AppBar & Bottom Navigation
  String get gpsActiveChip => isGerman ? 'GPS Aktiv' : 'GPS Active';
  String get gpsOffChip => isGerman ? 'GPS Aus' : 'GPS Off';
  String get navBackend => 'Backend';
  String get navTracker => 'GPS-Tracker';
  String get navSettings => isGerman ? 'Einstellungen' : 'Settings';

  // Backend-Tab
  String get pageLoadFailed =>
      isGerman ? 'Seite konnte nicht geladen werden.' : 'Page could not be loaded.';
  String get insecureHttpWarning => isGerman
      ? 'Verbindung nutzt unverschlüsseltes HTTP. Für den Produktivbetrieb HTTPS verwenden.'
      : 'Connection uses unencrypted HTTP. Use HTTPS for production.';
  String get backendUnreachableTitle =>
      isGerman ? 'Backend derzeit nicht erreichbar' : 'Backend currently unreachable';
  String get reloadButton => isGerman ? 'Erneut laden' : 'Reload';
  String get tooltipBack => isGerman ? 'Zurück' : 'Back';
  String get tooltipForward => isGerman ? 'Vorwärts' : 'Forward';
  String get tooltipReload => isGerman ? 'Neu laden' : 'Reload';
  String get noServerConfiguredTitle =>
      isGerman ? 'Noch kein Server konfiguriert' : 'No server configured yet';
  String get noServerConfiguredBackendBody => isGerman
      ? 'Lege zuerst unter „Einstellungen“ die URL deines TrackingPlatform-Backends und dein Device-Token (dvt_...) fest.'
      : 'First configure your TrackingPlatform backend URL and device token (dvt_...) under "Settings".';
  String get configureServerButton =>
      isGerman ? 'Server einrichten' : 'Configure server';

  // Tracker-Tab
  String get noticeTitle => isGerman ? 'Hinweis' : 'Notice';
  String get dismissButton => isGerman ? 'Schließen' : 'Dismiss';
  String get bootPausedTitle =>
      isGerman ? 'Tracking nach Neustart pausiert' : 'Tracking paused after reboot';
  String get bootPausedMessage => isGerman
      ? 'Android hat den automatischen Hintergrundstart nach dem Neustart blockiert. Tippe auf Fortsetzen, um das Tracking wieder zu starten.'
      : 'Android blocked automatic background start after reboot. Tap Resume to restart tracking.';
  String get resumeNowButton => isGerman ? 'Jetzt fortsetzen' : 'Resume now';
  String get trackerNoServerTitle =>
      isGerman ? 'Kein Server konfiguriert' : 'No server configured';
  String get trackerMissingTokenTitle =>
      isGerman ? 'Device-Token fehlt' : 'Device token missing';
  String get trackerNoServerMessage => isGerman
      ? 'Bitte zuerst einen Server unter „Einstellungen“ einrichten.'
      : 'Please configure a server under "Settings" first.';
  String get missingTokenMessage => isGerman
      ? 'Für den konfigurierten Server ist noch kein dvt_-Token hinterlegt.'
      : 'No dvt_ token is stored for the configured server yet.';
  String get goToSettingsButton =>
      isGerman ? 'Zu Einstellungen' : 'Go to Settings';
  String get checkBackgroundPermissionsTitle => isGerman
      ? 'Hintergrund-Berechtigungen prüfen'
      : 'Check background permissions';
  String get checkButton => isGerman ? 'Prüfen' : 'Check';
  String permissionHint(bool fine, bool background, bool notifications) {
    final missing = <String>[];
    if (!fine) {
      missing.add(isGerman ? 'Genauer Standort' : 'Precise location');
    }
    if (!background) {
      missing.add(
        isGerman ? 'Standort „Immer zulassen“' : 'Location "Allow all the time"',
      );
    }
    if (!notifications) {
      missing.add(isGerman ? 'Benachrichtigungen' : 'Notifications');
    }
    return isGerman
        ? 'Für zuverlässiges Hintergrund-Tracking fehlt noch: ${missing.join(', ')}.'
        : 'For reliable background tracking, please grant: ${missing.join(', ')}.';
  }

  String get noProfileLabel => isGerman ? 'Kein Profil' : 'No profile';
  String get motionMoving => isGerman ? 'Bewegung' : 'Moving';
  String get motionStationary => isGerman ? 'Stillstand' : 'Stationary';
  String trackingActiveTitle(String? motionState) {
    final label = motionState == 'stationary' ? motionStationary : motionMoving;
    return isGerman ? 'Tracking aktiv · $label' : 'Tracking active · $label';
  }

  String get trackingStoppedTitle =>
      isGerman ? 'Tracking gestoppt' : 'Tracking stopped';

  String get metricLastFix => isGerman ? 'Letzter Fix' : 'Last fix';
  String get metricAccuracy => isGerman ? 'Genauigkeit' : 'Accuracy';
  String get metricSpeed => isGerman ? 'Geschwindigkeit' : 'Speed';
  String get metricBattery => isGerman ? 'Akkuspannung' : 'Battery voltage';
  String get metricSignal => isGerman ? 'Mobilfunksignal' : 'Mobile signal';
  String get metricSource => isGerman ? 'Quelle' : 'Source';
  String get sourceGpsFallback => 'GPS (Fallback)';
  String get metricFixes =>
      isGerman ? 'Fixes (OK / Gefiltert)' : 'Fixes (OK / Filtered)';
  String get metricOperationMode =>
      isGerman ? 'Betriebsmodus' : 'Operation mode';
  String get modeOff => isGerman ? 'Aus' : 'Off';
  String get modeHeartbeat => 'Heartbeat';
  String get modeDebug => 'Debug';
  String get modeDebugAwake => isGerman ? 'Debug (wach)' : 'Debug (awake)';
  String get metricMotionState =>
      isGerman ? 'Bewegungsstatus' : 'Motion state';

  String get queueCardTitle =>
      isGerman ? 'Offline-Warteschlange & Upload' : 'Offline queue & upload';
  String get queuedLabel => isGerman ? 'Zwischengespeichert' : 'Queued';
  String positionsCount(int count) =>
      isGerman ? '$count Positionen' : '$count positions';
  String get lastSuccessLabel => isGerman ? 'Letzter Erfolg' : 'Last success';
  String get lastHttpStatusLabel =>
      isGerman ? 'Letzter HTTP-Status' : 'Last HTTP status';
  String get sendNowButton => isGerman ? 'Jetzt senden' : 'Send now';

  String? translateUploadError(String? code) {
    if (code == null || code.isEmpty) return null;
    if (isGerman) {
      return switch (code) {
        'unauthorized' => 'Device-Token ungültig oder widerrufen (HTTP 401).',
        'account_suspended' => 'Konto vorübergehend gesperrt (HTTP 403).',
        'rate_limited' =>
          'Zu viele Anfragen (HTTP 429) – automatischer Retry aktiv.',
        'network_error' =>
          'Keine Verbindung zum Server – Positionen bleiben lokal gesichert.',
        'missing_configuration' => 'Profil oder Device-Token fehlt.',
        'missing_permission' => 'Standort-Berechtigung fehlt.',
        'invalid_payload' => 'Server hat Payload abgelehnt (HTTP 400/422).',
        'invalid_response' =>
          'Ungültige Serverantwort auf HTTP 200 – Retry aktiv.',
        'payload_too_large' => 'Batch-Payload zu groß (HTTP 413).',
        'conflict_unknown' => 'Positionskonflikt gemeldet (HTTP 409).',
        _ => 'Upload-Fehler: $code',
      };
    }
    return switch (code) {
      'unauthorized' => 'Device token invalid or revoked (HTTP 401).',
      'account_suspended' => 'Account temporarily suspended (HTTP 403).',
      'rate_limited' => 'Too many requests (HTTP 429) – automatic retry active.',
      'network_error' =>
        'No server connection – positions stay buffered locally.',
      'missing_configuration' => 'Server configuration or device token missing.',
      'missing_permission' => 'Location permission missing.',
      'invalid_payload' => 'Server rejected payload (HTTP 400/422).',
      'invalid_response' => 'Invalid server response on HTTP 200 – retry active.',
      'payload_too_large' => 'Batch payload too large (HTTP 413).',
      'conflict_unknown' => 'Position identity conflict reported (HTTP 409).',
      _ => 'Upload error: $code',
    };
  }

  String translateUiError(String raw) {
    return switch (raw) {
      'ui_error:no_server' => isGerman
          ? 'Bitte zuerst einen Server konfigurieren.'
          : 'Please configure a server first.',
      'ui_error:missing_token' => isGerman
          ? 'Für dieses Profil ist noch kein Device-Token (dvt_...) gespeichert.'
          : 'No device token (dvt_...) is saved for this server yet.',
      'ui_error:missing_fine_location' => isGerman
          ? 'Für GPS-Tracking wird die genaue Standort-Berechtigung benötigt.'
          : 'Precise location permission is required for GPS tracking.',
      'ui_error:start_failed' => isGerman
          ? 'Tracking konnte nicht gestartet werden.'
          : 'Could not start tracking.',
      'ui_error:stop_failed' => isGerman
          ? 'Tracking konnte nicht gestoppt werden.'
          : 'Could not stop tracking.',
      'ui_error:flush_failed' => isGerman
          ? 'Upload konnte nicht angestoßen werden.'
          : 'Could not trigger upload.',
      _ => raw,
    };
  }

  // Einstellungen / Server-Verbindung & App-Einstellungen
  String get serverConnectionHeading =>
      isGerman ? 'Server-Verbindung' : 'Server connection';
  String get emptyServerCardDescription => isGerman
      ? 'Noch kein Server konfiguriert. Hinterlege die Backend-URL und ein im Gerät erzeugtes Device-Token (dvt_...), das du anschließend beim Gerät im Backend einträgst.'
      : 'No server configured yet. Enter the backend URL and a device-generated token (dvt_...) to register on your device in the backend.';
  String get tokenSavedBadge => isGerman ? 'Token gespeichert' : 'Token saved';
  String get tokenMissingBadge => isGerman ? 'Token fehlt' : 'Token missing';
  String sampleIntervalBadge(int sampleSec) =>
      isGerman ? 'Erfassung ${sampleSec}s' : 'Sample ${sampleSec}s';
  String uploadIntervalBadge(int uploadSec) => 'Upload ${uploadSec}s';
  String maxAccuracyBadge(int maxAccMeters) => '≤ ${maxAccMeters}m';
  String get editTooltip => isGerman ? 'Bearbeiten' : 'Edit';
  String get resetTooltip => isGerman ? 'Zurücksetzen' : 'Reset';

  String get appSettingsHeading =>
      isGerman ? 'App-Einstellungen' : 'App Settings';
  String get languageLabel => isGerman ? 'Sprache' : 'Language';
  String get languageSubtitle => isGerman
      ? 'Sprache der App-Oberfläche (unabhängig vom Backend).'
      : 'Language of the app interface (independent of the backend).';
  String get languageSystemOption => 'System';
  String get languageGermanOption => 'Deutsch';
  String get languageEnglishOption => 'English';

  String get permissionsHeading =>
      isGerman ? 'Android-Berechtigungen & Akku' : 'Android permissions & battery';
  String get refreshStatusTooltip =>
      isGerman ? 'Status aktualisieren' : 'Refresh status';
  String get permForegroundTitle =>
      isGerman ? 'Standort (Vordergrund)' : 'Location (foreground)';
  String get permForegroundAllowed =>
      isGerman ? 'Genauer Standort erlaubt' : 'Precise location allowed';
  String get permForegroundApproximate =>
      isGerman ? 'Nur ungenau' : 'Approximate only';
  String get permMissing => isGerman ? 'Fehlt' : 'Missing';
  String get allowButton => isGerman ? 'Erlauben' : 'Allow';
  String get permBackgroundTitle =>
      isGerman ? 'Standort im Hintergrund' : 'Background location';
  String get permBackgroundAllowed =>
      isGerman ? 'Immer zulassen aktiv' : 'Allow all the time active';
  String get permBackgroundLimited =>
      isGerman ? 'Nur bei App-Nutzung / fehlt' : 'Only while in use / missing';
  String get allowAlwaysButton => isGerman ? 'Immer zulassen' : 'Allow always';
  String get permNotificationsTitle =>
      isGerman ? 'Benachrichtigungen' : 'Notifications';
  String get permNotificationsAllowed => isGerman
      ? 'Erlaubt (Foreground-Hinweis sichtbar)'
      : 'Allowed (foreground notice visible)';
  String get permBatteryTitle =>
      isGerman ? 'Akku-Optimierung' : 'Battery optimization';
  String get permBatteryUnrestricted =>
      isGerman ? 'Uneingeschränkt (Ausnahme aktiv)' : 'Unrestricted (exemption active)';
  String get permBatteryRestricted => isGerman
      ? 'Eingeschränkt (App-Info → Akku → Uneingeschränkt)'
      : 'Restricted (App info → Battery → Unrestricted)';
  String get batteryExemptButton => isGerman ? 'Einstellungen' : 'Settings';
  String get openAndroidAppSettingsButton =>
      isGerman ? 'Android App-Einstellungen öffnen' : 'Open Android app settings';

  String get aboutTitle => isGerman
      ? 'Über JustWeird Tracking Platform'
      : 'About JustWeird Tracking Platform';
  String aboutMeta(String version) =>
      'App-ID: justweird.trackingplatform · Version $version';
  String get aboutBody => isGerman
      ? 'Standortdaten werden ausschließlich an das von dir konfigurierte TrackingPlatform-Backend gesendet und bei fehlender Verbindung lokal gepuffert.'
      : 'Location data is sent exclusively to your configured TrackingPlatform backend and buffered locally when offline.';
  String get showLicensesButton =>
      isGerman ? 'Open-Source-Lizenzen anzeigen' : 'Show open-source licenses';
  String get showTermsButton =>
      isGerman ? 'Nutzungsbedingungen' : 'Terms of use';
  String get showPrivacyButton =>
      isGerman ? 'Datenschutz & Standort' : 'Privacy & location';
  String get closeButton => isGerman ? 'Schließen' : 'Close';

  // Prominent Disclosure vor ACCESS_BACKGROUND_LOCATION
  String get bgDisclosureTitle => isGerman
      ? 'Hintergrund-Standortzugriff'
      : 'Background location access';
  String get bgDisclosureBody => isGerman
      ? 'Diese App erfasst Standortdaten im Hintergrund, um den von dir aktivierten GPS-Tracker auch dann fortzuführen, wenn die App geschlossen ist oder der Bildschirm ausgeschaltet ist.\n\n'
          'Die Standortdaten werden ausschließlich lokal in der Offline-Warteschlange (max. 60.000 Einträge) zwischengespeichert und an das von dir konfigurierte TrackingPlatform-Backend gesendet. Ohne deine ausdrückliche Aktivierung des GPS-Trackers findet keine Erfassung statt.\n\n'
          'Bei eigenem Backend (Self-Hosting) werden keine Daten an den App-Autor übertragen; bei Auswahl der gehosteten Plattform ${ServerProfile.hostedPlatformUrl} erfolgt die Übertragung ausschließlich an diese Instanz. Es werden keine Daten an Werbenetzwerke oder Analyse-Dienste übertragen.'
      : 'This app collects location data in the background to keep the GPS tracker you enabled running even when the app is closed or the screen is off.\n\n'
          'Location data is only buffered locally in the offline queue (up to 60,000 entries) and sent exclusively to the TrackingPlatform backend you configured. No tracking takes place unless you explicitly enable the GPS tracker.\n\n'
          'When using your own backend (self-hosting), no data is sent to the app author; if you choose the hosted platform ${ServerProfile.hostedPlatformUrl}, data is sent exclusively to that instance. No data is sent to advertising networks or analytics services.';
  String get bgDisclosureDeclineButton => isGerman ? 'Nicht jetzt' : 'Not now';
  String get bgDisclosureContinueButton => isGerman ? 'Weiter' : 'Continue';

  // In-App-Rechtsdialoge (Kurzfassung der Version 1.0, maßgeblich: deutsche Fassung)
  String get termsDialogTitle =>
      isGerman ? 'Nutzungsbedingungen (Version 1.0)' : 'Terms of use (Version 1.0)';
  String get termsDialogBody => isGerman
      ? 'JustWeird Tracking Platform – Mobile App (justweird.trackingplatform)\n'
          'Lizenzgeber: Manfred Kremser · Kontakt: app@justweird.one\n\n'
          '1. Private Nutzung: Kostenlos für private, nichtgeschäftliche Zwecke (inkl. Nutzung mit eigenem Backend und Selbst-Kompilierung).\n\n'
          '2. Änderungen & Weitergabe: Nur nichtgeschäftlich mit vollständigem Quellcode, diesen Bedingungen, den AGB, Drittlizenzhinweisen, eigenem Produktnamen, eigenem App-Symbol und eigener Anwendungs-/Bundle-ID (abweichend von justweird.trackingplatform) sowie sichtbarem Ursprungshinweis.\n\n'
          '3. Gewerbliche Nutzung: Jede geschäftliche, organisatorische oder dienstliche Nutzung sowie öffentliche/bezahlte App-Store-Veröffentlichung erfordert eine vorherige Vereinbarung mit Manfred Kremser.\n\n'
          '4. Haftung & Sprache: Es gelten ergänzend die AGB (Version 1.0). Keine Garantie für Ortungsgenauigkeit oder unterbrechungsfreie Hintergrundaufzeichnung. Bei Abweichungen ist die deutsche Fassung maßgeblich (App.de.md / AGB.de.md im Projektverzeichnis).'
      : 'JustWeird Tracking Platform – Mobile App (justweird.trackingplatform)\n'
          'Licensor: Manfred Kremser · Contact: app@justweird.one\n\n'
          '1. Private use: Free for private, noncommercial purposes (including use with your own backend and compiling from source).\n\n'
          '2. Modifications & distribution: Noncommercial only, with complete readable source code, these terms, the general terms, third-party notices, a distinct product name, app icon, and application/bundle ID (different from justweird.trackingplatform), and visible origin attribution.\n\n'
          '3. Commercial use: Any business, organizational, official, or public/paid app-store use requires prior agreement with Manfred Kremser.\n\n'
          '4. Liability & language: The General Terms and Conditions (Version 1.0) also apply. No guarantee of positioning accuracy or uninterrupted background recording. If versions differ, the German version prevails (App.de.md / AGB.de.md in the repository).';

  String get privacyDialogTitle => isGerman
      ? 'Datenschutz & Hintergrundstandort'
      : 'Privacy & background location';
  String get privacyDialogBody => isGerman
      ? 'Betriebsarten (Self-Hosting & gehostete Plattform): Bei eigenem Backend (Self-Hosting) übermittelt diese App keine Standort-, Konto-, Nutzungs- oder Telemetriedaten an Server von Manfred Kremser (Kontakt: app@justweird.one). Nur wenn du die gehostete Plattform ${ServerProfile.hostedPlatformUrl} ausdrücklich auswählst und konfigurierst, werden Daten an diese Instanz übermittelt. Verantwortlich für die serverseitige Speicherung ist der Betreiber des konfigurierten Backends.\n\n'
          'Standortdaten (inkl. ACCESS_BACKGROUND_LOCATION): Werden nur bei ausdrücklich eingeschaltetem GPS-Tracker (und optionalem Autostart nach Neustart) über einen sichtbaren Vordergrunddienst erhoben, auch bei geschlossener App.\n\n'
          'Übertragung & Puffer: Versand ausschließlich an deine konfigurierte Backend-URL (POST /index.php?route=api/v1/positions sowie Befehlsendpunkte). Offline-Puffer in lokaler SQLite-Warteschlange (max. 60.000 Einträge); Device-Token verschlüsselt im Android Keystore.\n\n'
          'Drittdienste: Keine Werbung, keine Analyse-SDKs. Standortbestimmung über Google Play-Dienste (FusedLocationProviderClient) mit Fallback auf Android LocationManager.\n\n'
          'Kontrolle & Löschung: Tracking jederzeit im Tab GPS-Tracker stoppen, Berechtigungen in den Android-App-Einstellungen widerrufen, lokale Daten über Zurücksetzen oder Deinstallation löschen (Details: Datenschutz-App.de.md).'
      : 'Hosting options (self-hosting & hosted platform): When using your own backend (self-hosting), this app does not send location, account, usage, or telemetry data to servers operated by Manfred Kremser (contact: app@justweird.one). Only if you explicitly choose and configure the hosted platform ${ServerProfile.hostedPlatformUrl} are data sent to that instance. The operator of your configured backend is responsible for server-side storage.\n\n'
          'Location data (including ACCESS_BACKGROUND_LOCATION): Collected only when the GPS tracker is explicitly enabled (and optional auto-start after reboot) via a visible foreground service, including when the app is closed.\n\n'
          'Transmission & buffer: Sent exclusively to your configured backend URL (POST /index.php?route=api/v1/positions and command endpoints). Local SQLite offline queue (up to 60,000 entries); device token encrypted in the Android Keystore.\n\n'
          'Third-party services: No ads, no analytics SDKs. Uses Google Play services (FusedLocationProviderClient) with fallback to Android LocationManager.\n\n'
          'Control & deletion: Stop tracking anytime in the GPS Tracker tab, revoke permissions in Android app settings, and remove local data via Reset or uninstalling the app (details: Datenschutz-App.de.md; German version prevails).';

  String get resetDialogTitle => isGerman
      ? 'Server-Konfiguration zurücksetzen?'
      : 'Reset server configuration?';
  String get resetDialogMessage => isGerman
      ? 'Die Server-Verbindung und das gespeicherte Device-Token werden dauerhaft entfernt.'
      : 'The server connection and the stored device token will be permanently removed.';
  String get cancelButton => isGerman ? 'Abbrechen' : 'Cancel';
  String get resetButton => isGerman ? 'Zurücksetzen' : 'Reset';

  // Server-Editor-Dialog
  String get editServerDialogTitle =>
      isGerman ? 'Server bearbeiten' : 'Edit server';
  String get configureServerDialogTitle =>
      isGerman ? 'Server einrichten' : 'Configure server';
  String get backendUrlLabel => isGerman ? 'Backend-URL' : 'Backend URL';
  String get backendUrlHint =>
      isGerman ? 'https://... oder http://...' : 'https://... or http://...';
  String get backendUrlInvalid => isGerman
      ? 'Gültige http://- oder https://-URL angeben.'
      : 'Enter a valid http:// or https:// URL.';
  String get deviceTokenLabel => 'Device-Token (dvt_...)';
  String get tokenEmptyHint => isGerman
      ? 'Noch kein Device-Token vorhanden'
      : 'No device token yet';
  String get generateTokenButton =>
      isGerman ? 'Neues Token erzeugen' : 'Generate new token';
  String get copyTokenTooltip =>
      isGerman ? 'Token kopieren' : 'Copy token';
  String get tokenDraftNotice => isGerman
      ? 'Neues Token erzeugt. Tippe auf Speichern, um es zu übernehmen.'
      : 'New token generated. Tap Save to apply it.';
  String get tokenCopiedNotice => isGerman
      ? 'Token in die Zwischenablage kopiert.'
      : 'Token copied to clipboard.';
  String get sampleIntervalLabel =>
      isGerman ? 'Erfassung (s)' : 'Sample (s)';
  String get uploadIntervalLabel => isGerman ? 'Upload (s)' : 'Upload (s)';
  String get maxAccuracyLabel =>
      isGerman ? 'Max. Genauigkeit (m)' : 'Max accuracy (m)';
  String get warmupLabel => isGerman ? 'Warmup (s)' : 'Warmup (s)';
  String numberRangeError(int min, int max) =>
      isGerman ? 'Zahl zwischen $min und $max' : 'Number between $min and $max';
  String get autoStartOnBootTitle =>
      isGerman ? 'Autostart nach Neustart' : 'Auto-start after reboot';
  String get autoStartOnBootSubtitle => isGerman
      ? 'Versucht aktives Tracking nach Handy-Neustart wieder aufzunehmen.'
      : 'Attempts to resume active tracking after device reboot.';
  String get saveButton => isGerman ? 'Speichern' : 'Save';

  // Landingpage & Einstieg aus Einstellungen
  String get landingWelcomeTitle => isGerman
      ? 'Willkommen bei der Tracking Platform'
      : 'Welcome to Tracking Platform';
  String get landingIntroLead => isGerman
      ? 'Willkommen bei der Tracking-App zur Tracking Platform. Du hast zwei Möglichkeiten:'
      : 'Welcome to the Tracking Platform app. You have two options:';
  String get landingOptionHostedTitle =>
      isGerman ? 'Gehostete Plattform' : 'Hosted platform';
  String get landingOptionHostedBody => isGerman
      ? 'Nutze die von uns gehostete Plattform unter ${ServerProfile.hostedPlatformUrl}.'
      : 'Use our hosted platform at ${ServerProfile.hostedPlatformUrl}.';
  String get landingOptionSelfHostTitle =>
      isGerman ? 'Eigenes Backend (Self-Hosting)' : 'Self-hosted backend';
  String get landingOptionSelfHostBody => isGerman
      ? 'Hoste dein eigenes Backend auf einem handelsüblichen Webspace.'
      : 'Host your own backend on standard shared web hosting.';
  String get landingDevNotice => isGerman
      ? 'Das gesamte System befindet sich derzeit noch in der Entwicklungsphase und wurde so konzipiert, dass die Hardware-Anforderungen so gering wie möglich bleiben.'
      : 'The entire system is currently still under development and was designed to keep hardware requirements as low as possible.';
  String get landingHowToTitle =>
      isGerman ? 'Reihenfolge zur Inbetriebnahme' : 'Setup steps';
  String get landingStepA => isGerman
      ? 'Server-URL in der App eintragen, Geräte-Token erzeugen und in die Zwischenablage kopieren.'
      : 'Enter the server URL in the app, generate a device token, and copy it to the clipboard.';
  String get landingStepB => isGerman
      ? 'Auf dem Server manuell ein Konto registrieren und anmelden.'
      : 'Manually register an account on the server and sign in.';
  String get landingStepC => isGerman
      ? 'Auf dem Server ein Gerät anlegen und das kopierte Geräte-Token dort eintragen.'
      : 'Create a device on the server and enter the copied device token.';
  String get landingSetupTitle =>
      isGerman ? 'Einrichtung starten' : 'Start setup';
  String get landingSetupBody => isGerman
      ? 'Starte direkt mit der Einrichtung oder schließe diese Übersicht:'
      : 'Start setup right away or close this overview:';
  String get landingQuickAuthButton =>
      isGerman ? '1-Click-Setup' : '1-Click Setup';
  String get landingSetupCustomButton =>
      isGerman ? 'Setup starten' : 'Start setup';
  String get landingCloseButton =>
      isGerman ? 'Landingpage schließen' : 'Close landing page';
  String get landingBackTooltip =>
      isGerman ? 'Zurück zu den Einstellungen' : 'Back to Settings';
  String get landingCardHeading =>
      isGerman ? 'Einleitung & Kurzanleitung' : 'Introduction & quick guide';
  String get landingCardBody => isGerman
      ? 'Zeigt die Startseite mit der Übersicht zu den Betriebsarten und der Schritt-für-Schritt-Einrichtung erneut an.'
      : 'Re-open the start page with an overview of hosting options and step-by-step setup instructions.';
  String get openLandingPageButton =>
      isGerman ? 'Startseite öffnen' : 'Open start page';

  // 1-Click-Setup (Quick-Auth)
  String get quickAuthTitle => isGerman ? '1-Click-Setup' : '1-Click Setup';
  String get quickAuthSubtitle => isGerman
      ? 'Konto anlegen oder anmelden und dieses Smartphone automatisch als Gerät verknüpfen.'
      : 'Create an account or sign in and automatically register this smartphone as a device.';
  String get quickAuthServerLabel => isGerman ? 'Server' : 'Server';
  String get quickAuthChangeServerButton =>
      isGerman ? 'Server ändern' : 'Change server';
  String get quickAuthReloadInfoButton =>
      isGerman ? 'Server laden' : 'Load server';
  String get quickAuthLoadingInfo => isGerman
      ? 'Verbinde mit dem Backend …'
      : 'Connecting to backend …';
  String get quickAuthInfoLoadError => isGerman
      ? 'Rechtstext-Informationen konnten nicht vom Server geladen werden.'
      : 'Could not load legal document links from the server.';
  String get quickAuthEmailLabel => isGerman ? 'E-Mail' : 'Email';
  String get quickAuthEmailInvalid => isGerman
      ? 'Bitte eine gültige E-Mail-Adresse eingeben.'
      : 'Please enter a valid email address.';
  String get quickAuthPasswordLabel => isGerman ? 'Passwort' : 'Password';
  String quickAuthPasswordHelper(int minLength) => isGerman
      ? 'Mindestens $minLength Zeichen'
      : 'At least $minLength characters';
  String quickAuthPasswordTooShort(int minLength) => isGerman
      ? 'Das Passwort muss mindestens $minLength Zeichen lang sein.'
      : 'The password must be at least $minLength characters long.';
  String get quickAuthShowPasswordTooltip =>
      isGerman ? 'Passwort anzeigen' : 'Show password';
  String get quickAuthHidePasswordTooltip =>
      isGerman ? 'Passwort verbergen' : 'Hide password';
  String get quickAuthLegalPrefix =>
      isGerman ? 'Ich akzeptiere die ' : 'I accept the ';
  String get quickAuthLegalTermsLink => isGerman ? 'AGB' : 'Terms of Service';
  String get quickAuthLegalAnd => isGerman ? ' und die ' : ' and the ';
  String get quickAuthLegalPrivacyLink =>
      isGerman ? 'Datenschutzerklärung' : 'Privacy Policy';
  String get quickAuthLegalSuffix =>
      isGerman ? ' des gewählten Backends.' : ' of the selected backend.';
  String get quickAuthLegalRequiredError => isGerman
      ? 'Bitte AGB und Datenschutzerklärung bestätigen.'
      : 'Please accept the Terms of Service and Privacy Policy.';
  String get quickAuthSavingLabel =>
      isGerman ? 'Wird eingerichtet …' : 'Setting up …';
  String get quickAuthLegalDialogClose => isGerman ? 'Schließen' : 'Close';
  String get quickAuthImprintLink => isGerman ? 'Impressum' : 'Imprint';
  String get quickAuthPendingNoticeTitle => isGerman
      ? 'E-Mail-Adresse bestätigen'
      : 'Verify your email address';
  String get quickAuthPendingNoticeBody => isGerman
      ? 'Dein Konto und dieses Gerät wurden erstellt, aber deine E-Mail-Adresse ist noch nicht bestätigt. Bitte öffne den Bestätigungslink in deiner E-Mail — danach bist du im Backend automatisch angemeldet. Bitte erteile anschließend in den Einstellungen noch die benötigten Berechtigungen.'
      : 'Your account and this device have been created, but your email address is not verified yet. Please open the verification link in your email — afterwards you will be signed in automatically in the backend. Next, please grant the required permissions in Settings.';
  String get quickAuthPendingNoticeButton => isGerman ? 'Verstanden' : 'Got it';
  String get quickAuthServerUnloadedError => isGerman
      ? 'Bitte zuerst „Server laden“ tippen, um die Rechtstexte des geänderten Servers zu laden.'
      : 'Please tap "Load server" first to load the legal documents of the changed server.';

  String translateQuickAuthError(String code) {
    return switch (code) {
      'email' => quickAuthEmailInvalid,
      'password_length' => isGerman
          ? 'Das Passwort muss zwischen 8 und 1024 Zeichen lang sein.'
          : 'The password must be between 8 and 1024 characters long.',
      'invalid_credentials' => isGerman
          ? 'E-Mail oder Passwort ist nicht korrekt.'
          : 'Email or password is incorrect.',
      'legal_consent_required' => isGerman
          ? 'Die AGB oder Datenschutzerklärung wurden aktualisiert. Bitte erneut bestätigen.'
          : 'The Terms or Privacy Policy were updated. Please confirm again.',
      'disposable_email' => isGerman
          ? 'Diese E-Mail-Domain wird nicht akzeptiert.'
          : 'This email domain is not accepted.',
      'device_limit' => isGerman
          ? 'Das Gerätelimit für dieses Konto ist erreicht.'
          : 'The device limit for this account has been reached.',
      'token_already_registered' => isGerman
          ? 'Dieses Geräte-Token ist bereits vergeben. Bitte erneut versuchen.'
          : 'This device token is already registered. Please try again.',
      'email_exists' => isGerman
          ? 'Diese E-Mail-Adresse ist bereits registriert.'
          : 'This email address is already registered.',
      'login_rate_limit' || 'registration_rate_limit' => isGerman
          ? 'Zu viele Versuche in kurzer Zeit. Bitte kurz warten und erneut versuchen.'
          : 'Too many attempts in a short time. Please wait briefly and try again.',
      'mail_delivery' => isGerman
          ? 'Die Bestätigungs-E-Mail konnte gerade nicht versendet werden. Bitte später erneut versuchen.'
          : 'The verification email could not be sent right now. Please try again later.',
      'setup_required' || 'maintenance' => isGerman
          ? 'Der Server befindet sich im Wartungsmodus oder ist noch nicht eingerichtet.'
          : 'The server is currently under maintenance or not set up yet.',
      'network_error' => isGerman
          ? 'Backend nicht erreichbar. Bitte Verbindung und Server-URL prüfen.'
          : 'Backend unreachable. Please check your connection and server URL.',
      _ => isGerman
          ? 'Einrichtung fehlgeschlagen. Bitte später erneut versuchen.'
          : 'Setup failed. Please try again later.',
    };
  }
}

/// Stellt die aufgelösten [AppStrings] im Widget-Baum bereit.
class AppStringsScope extends InheritedWidget {
  final AppStrings strings;

  const AppStringsScope({
    super.key,
    required this.strings,
    required super.child,
  });

  static AppStrings of(BuildContext context) {
    final scope = context.dependOnInheritedWidgetOfExactType<AppStringsScope>();
    return scope?.strings ?? AppStrings.en();
  }

  @override
  bool updateShouldNotify(AppStringsScope oldWidget) {
    return oldWidget.strings.languageCode != strings.languageCode;
  }
}
