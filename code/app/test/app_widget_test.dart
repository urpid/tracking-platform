import 'dart:async';

import 'package:flutter/foundation.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:shared_preferences/shared_preferences.dart';
import 'package:trackingplatform/app.dart';
import 'package:trackingplatform/core/i18n/app_strings.dart';
import 'package:trackingplatform/core/legal/app_legal_notices.dart';
import 'package:trackingplatform/core/models/permissions_status.dart';
import 'package:trackingplatform/core/models/server_profile.dart';
import 'package:trackingplatform/core/models/tracker_status.dart';
import 'package:trackingplatform/core/platform/tracker_platform.dart';
import 'package:trackingplatform/core/state/app_state.dart';
import 'package:trackingplatform/core/storage/profile_repository.dart';

class _FakeTokenStore implements SecureTokenStore {
  final Map<String, String> tokens = <String, String>{};

  @override
  Future<void> delete(String key) async => tokens.remove(key);

  @override
  Future<String?> read(String key) async => tokens[key];

  @override
  Future<void> write(String key, String value) async => tokens[key] = value;
}

class _FakeTrackerPlatform implements TrackerPlatformApi {
  final StreamController<TrackerStatus> _controller =
      StreamController<TrackerStatus>.broadcast();

  TrackerStatus currentStatus = const TrackerStatus.empty();
  PermissionsStatus currentPerms = const PermissionsStatus(
    fineLocation: true,
    coarseLocation: true,
    backgroundLocation: true,
    notifications: true,
    batteryOptimizationIgnored: true,
    androidSdkInt: 35,
  );
  int flushCalls = 0;
  int backgroundPermissionRequests = 0;
  final List<String> languageSyncCalls = <String>[];

  @override
  Stream<TrackerStatus> get statusStream => _controller.stream;

  @override
  Future<PermissionsStatus> getPermissionsStatus() async => currentPerms;

  @override
  Future<TrackerStatus> getStatus() async => currentStatus;

  @override
  Future<TrackerStatus> startTracking(
    ServerProfile profile,
    String deviceToken,
  ) async {
    currentStatus = currentStatus.copyWith(
      isRunning: true,
      isPausedAfterBoot: false,
      activeProfileId: profile.id,
      activeProfileName: '',
      locationProvider: 'fused',
      batteryVoltage: 4.11,
      signalDbm: -83,
      queuedCount: 3,
      motionState: 'moving',
      operationMode: 'heartbeat',
    );
    _controller.add(currentStatus);
    return currentStatus;
  }

  @override
  Future<TrackerStatus> stopTracking() async {
    currentStatus = currentStatus.copyWith(isRunning: false);
    _controller.add(currentStatus);
    return currentStatus;
  }

  @override
  Future<TrackerStatus> flushNow() async {
    flushCalls++;
    currentStatus = currentStatus.copyWith(
      queuedCount: 0,
      lastUploadHttpStatus: 200,
      lastUploadSuccessMs: 1760000000000,
      lastUploadError: null,
    );
    _controller.add(currentStatus);
    return currentStatus;
  }

  @override
  Future<TrackerStatus> updateConfig(
    ServerProfile profile,
    String deviceToken,
  ) async {
    currentStatus = currentStatus.copyWith(
      activeProfileId: profile.id,
      activeProfileName: '',
    );
    return currentStatus;
  }

  @override
  Future<void> setAppLanguage(String languageKey) async {
    languageSyncCalls.add(languageKey);
  }

  @override
  Future<void> openAppSettings() async {}

  @override
  Future<PermissionsStatus> requestBackgroundLocationPermission() async {
    backgroundPermissionRequests++;
    return currentPerms;
  }

  @override
  Future<PermissionsStatus> requestBatteryOptimizationExemption() async =>
      currentPerms;

  @override
  Future<PermissionsStatus> requestForegroundLocationPermission() async =>
      currentPerms;

  @override
  Future<PermissionsStatus> requestNotificationPermission() async =>
      currentPerms;

  @override
  Future<bool> setWebViewCookies(
    String url,
    List<String> cookieHeaders,
  ) async =>
      true;
}

Future<void> _tapLandingAction(WidgetTester tester, Key key) async {
  final finder = find.byKey(key);
  await tester.scrollUntilVisible(
    finder,
    200.0,
    scrollable: find.byType(Scrollable).first,
  );
  await tester.pumpAndSettle();
  await tester.tap(finder);
  await tester.pumpAndSettle();
}

void main() {
  testWidgets('3-Tab-Workflow: Profil anlegen, Backend-Stub & Tracker starten/flushen', (
    WidgetTester tester,
  ) async {
    tester.platformDispatcher.localesTestValue = const <Locale>[Locale('de', 'DE')];
    addTearDown(tester.platformDispatcher.clearLocalesTestValue);

    SharedPreferences.setMockInitialValues(<String, Object>{});
    final prefs = await SharedPreferences.getInstance();
    final repo = ProfileRepository(
      preferences: prefs,
      tokenStore: _FakeTokenStore(),
    );
    final fakePlatform = _FakeTrackerPlatform();
    final appState = AppState(repository: repo, platform: fakePlatform);
    await appState.initialize();

    await tester.pumpWidget(
      TrackingPlatformApp(
        appState: appState,
        webViewBuilder: (context, profile) => Center(
          child: Text('WEBVIEW:${profile.serverUrl}'),
        ),
      ),
    );
    await tester.pumpAndSettle();

    // Erststart ohne Server -> Landingpage sichtbar, Option c schließt in die 3 Tabs
    expect(find.byKey(const Key('landing_page')), findsOneWidget);
    await _tapLandingAction(tester, const Key('landing_close_button'));
    expect(find.byKey(const Key('landing_page')), findsNothing);

    // Startbild ohne Server -> Hinweis + Wechsel zu Einstellungen
    expect(find.text('Noch kein Server konfiguriert'), findsOneWidget);
    await tester.tap(find.text('Server einrichten'));
    await tester.pumpAndSettle();

    // Server konfigurieren
    await tester.tap(find.byKey(const Key('add_profile_button')));
    await tester.pumpAndSettle();

    expect(find.byKey(const Key('profile_name_field')), findsNothing);
    final intervalField = tester.widget<TextField>(
      find.descendant(
        of: find.widgetWithText(TextFormField, 'Erfassung (s)'),
        matching: find.byType(TextField),
      ),
    );
    expect(intervalField.controller?.text, '2');
    await tester.enterText(
      find.byKey(const Key('profile_url_field')),
      'https://nearbyyou.justweird.one/tracking-test/',
    );
    await tester.tap(find.byKey(const Key('generate_token_button')));
    await tester.pumpAndSettle();
    expect(
      find.text(
        'Neues Token erzeugt. Tippe auf Speichern, um es zu übernehmen.',
      ),
      findsOneWidget,
    );
    final tokenField = tester.widget<EditableText>(
      find.descendant(
        of: find.byKey(const Key('profile_token_field')),
        matching: find.byType(EditableText),
      ),
    );
    expect(tokenField.readOnly, isTrue);
    expect(tokenField.obscureText, isFalse);
    expect(tokenField.controller.text, startsWith('dvt_'));
    await tester.tap(find.byKey(const Key('save_profile_button')));
    await tester.pumpAndSettle();

    expect(
      find.text('https://nearbyyou.justweird.one/tracking-test'),
      findsOneWidget,
    );
    expect(find.text('Token gespeichert'), findsOneWidget);
    // Kein weiteres Profil anlegbar, stattdessen Bearbeiten & Zurücksetzen
    expect(find.byKey(const Key('add_profile_button')), findsNothing);
    expect(find.byKey(const Key('edit_profile_button')), findsOneWidget);
    expect(find.byKey(const Key('delete_profile_button')), findsOneWidget);

    // Zurück zum Backend-Tab -> WebView zeigt normalisierte URL
    await tester.tap(find.text('Backend'));
    await tester.pumpAndSettle();
    expect(
      find.text('WEBVIEW:https://nearbyyou.justweird.one/tracking-test'),
      findsOneWidget,
    );

    // Wechsel zum GPS-Tracker-Tab -> Starten & Jetzt senden
    await tester.tap(find.text('GPS-Tracker'));
    await tester.pumpAndSettle();
    expect(find.text('Tracking gestoppt'), findsOneWidget);

    // Gesamte Karte ist antippbar
    await tester.tap(find.text('Tracking gestoppt'));
    await tester.pumpAndSettle();

    expect(find.text('Tracking aktiv · Bewegung'), findsOneWidget);
    expect(find.text('4.11 V'), findsOneWidget);
    expect(find.text('Mobilfunksignal'), findsOneWidget);
    expect(find.text('-83 dBm'), findsOneWidget);
    expect(find.text('Heartbeat'), findsOneWidget);
    expect(find.text('Bewegung'), findsOneWidget);
    await tester.scrollUntilVisible(
      find.byKey(const Key('tracker_flush_button')),
      200.0,
      scrollable: find.byType(Scrollable).first,
    );
    await tester.pumpAndSettle();
    expect(find.text('3 Positionen'), findsOneWidget);

    await tester.tap(find.byKey(const Key('tracker_flush_button')));
    await tester.pumpAndSettle();

    expect(fakePlatform.flushCalls, 1);
    expect(find.text('0 Positionen'), findsOneWidget);
    expect(find.text('200'), findsOneWidget);
  });

  testWidgets('Boot-Pause-Banner wird bei isPausedAfterBoot angezeigt', (
    WidgetTester tester,
  ) async {
    tester.platformDispatcher.localesTestValue = const <Locale>[Locale('de', 'DE')];
    addTearDown(tester.platformDispatcher.clearLocalesTestValue);

    SharedPreferences.setMockInitialValues(<String, Object>{});
    final prefs = await SharedPreferences.getInstance();
    final repo = ProfileRepository(
      preferences: prefs,
      tokenStore: _FakeTokenStore(),
    );
    await repo.saveProfile(
      ServerProfile(
        id: 'p1',
        serverUrl: 'https://example.org',
      ),
      newToken: 'dvt_ABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789abcde',
    );
    final fakePlatform = _FakeTrackerPlatform()
      ..currentStatus = const TrackerStatus.empty().copyWith(
        isPausedAfterBoot: true,
        activeProfileId: 'p1',
        activeProfileName: 'Test',
      );
    final appState = AppState(repository: repo, platform: fakePlatform);
    await appState.initialize();

    await tester.pumpWidget(
      TrackingPlatformApp(
        appState: appState,
        webViewBuilder: (context, profile) => const SizedBox.shrink(),
      ),
    );
    await tester.pumpAndSettle();

    await tester.tap(find.text('GPS-Tracker'));
    await tester.pumpAndSettle();

    expect(find.text('Tracking nach Neustart pausiert'), findsOneWidget);
    await tester.tap(find.text('Jetzt fortsetzen'));
    await tester.pumpAndSettle();

    expect(find.text('Tracking aktiv · Bewegung'), findsOneWidget);
    expect(find.text('Tracking nach Neustart pausiert'), findsNothing);
  });

  testWidgets('Manueller Sprachumschalter in Kachel App-Einstellungen wechselt live zwischen Deutsch und Englisch', (
    WidgetTester tester,
  ) async {
    tester.platformDispatcher.localesTestValue = const <Locale>[Locale('de', 'DE')];
    addTearDown(tester.platformDispatcher.clearLocalesTestValue);

    SharedPreferences.setMockInitialValues(<String, Object>{});
    final prefs = await SharedPreferences.getInstance();
    final repo = ProfileRepository(
      preferences: prefs,
      tokenStore: _FakeTokenStore(),
    );
    final fakePlatform = _FakeTrackerPlatform();
    final appState = AppState(
      repository: repo,
      platform: fakePlatform,
    );
    await appState.initialize();

    await tester.pumpWidget(
      TrackingPlatformApp(
        appState: appState,
        webViewBuilder: (context, profile) => const SizedBox.shrink(),
      ),
    );
    await tester.pumpAndSettle();

    // Erststart ohne Server -> Landingpage schließen, dann zu Einstellungen wechseln
    expect(find.byKey(const Key('landing_page')), findsOneWidget);
    await _tapLandingAction(tester, const Key('landing_close_button'));
    await tester.tap(find.text('Einstellungen'));
    await tester.pumpAndSettle();

    expect(find.text('App-Einstellungen'), findsOneWidget);
    expect(find.text('Server-Verbindung'), findsOneWidget);
    expect(find.byKey(const Key('app_language_selector')), findsOneWidget);
    final segmented = tester.widget<SegmentedButton<AppLanguage>>(
      find.byKey(const Key('app_language_selector')),
    );
    expect(
      segmented.segments.map((s) => s.value).toList(),
      <AppLanguage>[AppLanguage.system, AppLanguage.en, AppLanguage.de],
    );
    expect(find.text('GPS Aus'), findsOneWidget);
    expect(fakePlatform.languageSyncCalls, contains('system'));

    // Auf Englisch umschalten
    await tester.tap(find.byKey(const Key('lang_option_en')));
    await tester.pumpAndSettle();

    expect(repo.loadAppLanguage(), AppLanguage.en);
    expect(fakePlatform.languageSyncCalls.last, 'en');
    expect(find.text('App Settings'), findsOneWidget);
    expect(find.text('Server connection'), findsOneWidget);
    expect(find.text('Android permissions & battery'), findsOneWidget);
    expect(find.text('Settings'), findsOneWidget);
    expect(find.text('GPS Off'), findsOneWidget);

    // Zurück auf Deutsch umschalten
    await tester.tap(find.byKey(const Key('lang_option_de')));
    await tester.pumpAndSettle();

    expect(repo.loadAppLanguage(), AppLanguage.de);
    expect(fakePlatform.languageSyncCalls.last, 'de');
    expect(find.text('App-Einstellungen'), findsOneWidget);
    expect(find.text('Server-Verbindung'), findsOneWidget);
    expect(find.text('GPS Aus'), findsOneWidget);
  });

  testWidgets('Prominent Disclosure vor ACCESS_BACKGROUND_LOCATION fragt erst nach Zustimmung an', (
    WidgetTester tester,
  ) async {
    tester.platformDispatcher.localesTestValue = const <Locale>[Locale('de', 'DE')];
    addTearDown(tester.platformDispatcher.clearLocalesTestValue);

    SharedPreferences.setMockInitialValues(<String, Object>{});
    final prefs = await SharedPreferences.getInstance();
    final repo = ProfileRepository(
      preferences: prefs,
      tokenStore: _FakeTokenStore(),
    );
    final fakePlatform = _FakeTrackerPlatform()
      ..currentPerms = const PermissionsStatus(
        fineLocation: true,
        coarseLocation: true,
        backgroundLocation: false,
        notifications: true,
        batteryOptimizationIgnored: true,
        androidSdkInt: 35,
      );
    final appState = AppState(repository: repo, platform: fakePlatform);
    await appState.initialize();

    await tester.pumpWidget(
      TrackingPlatformApp(
        appState: appState,
        webViewBuilder: (context, profile) => const SizedBox.shrink(),
      ),
    );
    await tester.pumpAndSettle();

    // Erststart -> Landingpage schließen
    expect(find.byKey(const Key('landing_page')), findsOneWidget);
    await _tapLandingAction(tester, const Key('landing_close_button'));
    await tester.tap(find.text('Einstellungen'));
    await tester.pumpAndSettle();

    await tester.scrollUntilVisible(
      find.byKey(const Key('request_background_location_button')),
      200.0,
      scrollable: find.byType(Scrollable).first,
    );
    await tester.pumpAndSettle();

    // 1. Ablehnen -> native Anfrage darf NICHT ausgelöst werden (DE)
    await tester.tap(find.byKey(const Key('request_background_location_button')));
    await tester.pumpAndSettle();
    expect(find.byKey(const Key('bg_disclosure_dialog')), findsOneWidget);
    expect(find.textContaining('Bei eigenem Backend (Self-Hosting)'), findsOneWidget);
    expect(find.textContaining('https://tp.justweird.one'), findsOneWidget);
    expect(
      find.textContaining('Es werden keine Daten an den App-Autor, an Werbenetzwerke'),
      findsNothing,
    );
    expect(fakePlatform.backgroundPermissionRequests, 0);

    await tester.tap(find.byKey(const Key('bg_disclosure_cancel')));
    await tester.pumpAndSettle();
    expect(find.byKey(const Key('bg_disclosure_dialog')), findsNothing);
    expect(fakePlatform.backgroundPermissionRequests, 0);

    // 2. Englisch prüfen & bestätigen -> native Anfrage wird genau einmal ausgelöst
    await appState.setAppLanguage(AppLanguage.en);
    await tester.pumpAndSettle();
    await tester.tap(find.byKey(const Key('request_background_location_button')));
    await tester.pumpAndSettle();
    expect(find.byKey(const Key('bg_disclosure_dialog')), findsOneWidget);
    expect(find.textContaining('When using your own backend (self-hosting)'), findsOneWidget);
    expect(find.textContaining('https://tp.justweird.one'), findsOneWidget);
    expect(
      find.textContaining('No data is sent to the app author, advertising networks'),
      findsNothing,
    );

    await tester.tap(find.byKey(const Key('bg_disclosure_continue')));
    await tester.pumpAndSettle();
    expect(find.byKey(const Key('bg_disclosure_dialog')), findsNothing);
    expect(fakePlatform.backgroundPermissionRequests, 1);
  });

  testWidgets('In-App Nutzungsbedingungen, Datenschutzhinweis (DE/EN) und native Drittlizenzen', (
    WidgetTester tester,
  ) async {
    tester.platformDispatcher.localesTestValue = const <Locale>[Locale('de', 'DE')];
    addTearDown(tester.platformDispatcher.clearLocalesTestValue);

    SharedPreferences.setMockInitialValues(<String, Object>{});
    final prefs = await SharedPreferences.getInstance();
    final repo = ProfileRepository(
      preferences: prefs,
      tokenStore: _FakeTokenStore(),
    );
    final appState = AppState(
      repository: repo,
      platform: _FakeTrackerPlatform(),
    );
    await appState.initialize();

    await tester.pumpWidget(
      TrackingPlatformApp(
        appState: appState,
        webViewBuilder: (context, profile) => const SizedBox.shrink(),
      ),
    );
    await tester.pumpAndSettle();

    // Erststart -> Landingpage schließen
    expect(find.byKey(const Key('landing_page')), findsOneWidget);
    await _tapLandingAction(tester, const Key('landing_close_button'));
    await tester.tap(find.text('Einstellungen'));
    await tester.pumpAndSettle();

    // Deutsch: Nutzungsbedingungen & Datenschutz öffnen/schließen
    await tester.scrollUntilVisible(
      find.byKey(const Key('show_terms_button')),
      200.0,
      scrollable: find.byType(Scrollable).first,
    );
    await tester.pumpAndSettle();

    await tester.tap(find.byKey(const Key('show_terms_button')));
    await tester.pumpAndSettle();
    expect(find.byKey(const Key('legal_terms_dialog')), findsOneWidget);
    expect(find.text('Nutzungsbedingungen (Version 1.0)'), findsOneWidget);
    await tester.tap(find.text('Schließen'));
    await tester.pumpAndSettle();
    expect(find.byKey(const Key('legal_terms_dialog')), findsNothing);

    await tester.tap(find.byKey(const Key('show_privacy_button')));
    await tester.pumpAndSettle();
    expect(find.byKey(const Key('legal_privacy_dialog')), findsOneWidget);
    expect(find.text('Datenschutz & Hintergrundstandort'), findsOneWidget);
    expect(find.textContaining('Bei eigenem Backend (Self-Hosting)'), findsOneWidget);
    expect(find.textContaining('https://tp.justweird.one'), findsOneWidget);
    expect(find.textContaining('Self-Hosting-Prinzip'), findsNothing);
    await tester.tap(find.text('Schließen'));
    await tester.pumpAndSettle();
    expect(find.byKey(const Key('legal_privacy_dialog')), findsNothing);

    // Englisch umschalten und Dialoge erneut prüfen
    await appState.setAppLanguage(AppLanguage.en);
    await tester.pumpAndSettle();

    await tester.tap(find.byKey(const Key('show_terms_button')));
    await tester.pumpAndSettle();
    expect(find.text('Terms of use (Version 1.0)'), findsOneWidget);
    await tester.tap(find.text('Close'));
    await tester.pumpAndSettle();

    await tester.tap(find.byKey(const Key('show_privacy_button')));
    await tester.pumpAndSettle();
    expect(find.text('Privacy & background location'), findsOneWidget);
    expect(find.textContaining('When using your own backend (self-hosting)'), findsOneWidget);
    expect(find.textContaining('https://tp.justweird.one'), findsOneWidget);
    expect(find.textContaining('Self-hosting principle'), findsNothing);
    await tester.tap(find.text('Close'));
    await tester.pumpAndSettle();

    // Native Android-Drittlizenzen in LicenseRegistry prüfen
    registerAppNativeLicenses();
    final registeredPackages = <String>{};
    await for (final entry in LicenseRegistry.licenses) {
      registeredPackages.addAll(entry.packages);
    }
    expect(registeredPackages, contains('androidx.core:core-ktx (1.15.0)'));
    expect(registeredPackages, contains('androidx.work:work-runtime-ktx (2.10.0)'));
    expect(
      registeredPackages,
      contains('com.google.android.gms:play-services-location (21.3.0)'),
    );
  });

  testWidgets('MaterialApp lokalisiert showLicensePage bei DE-App-Sprache trotz englischem System', (
    WidgetTester tester,
  ) async {
    tester.platformDispatcher.localesTestValue = const <Locale>[Locale('en', 'US')];
    addTearDown(tester.platformDispatcher.clearLocalesTestValue);

    SharedPreferences.setMockInitialValues(<String, Object>{});
    final prefs = await SharedPreferences.getInstance();
    final repo = ProfileRepository(
      preferences: prefs,
      tokenStore: _FakeTokenStore(),
    );
    final appState = AppState(
      repository: repo,
      platform: _FakeTrackerPlatform(),
    );
    await appState.initialize();
    await appState.setAppLanguage(AppLanguage.de);

    await tester.pumpWidget(
      TrackingPlatformApp(
        appState: appState,
        webViewBuilder: (context, profile) => const SizedBox.shrink(),
      ),
    );
    await tester.pumpAndSettle();

    // Erststart -> Landingpage schließen
    expect(find.byKey(const Key('landing_page')), findsOneWidget);
    await _tapLandingAction(tester, const Key('landing_close_button'));
    await tester.tap(find.text('Einstellungen'));
    await tester.pumpAndSettle();
    await tester.scrollUntilVisible(
      find.byKey(const Key('show_licenses_button')),
      200.0,
      scrollable: find.byType(Scrollable).first,
    );
    await tester.pumpAndSettle();
    await tester.tap(find.byKey(const Key('show_licenses_button')));
    await tester.pumpAndSettle();

    expect(find.text('Lizenzen'), findsOneWidget);
    expect(find.text('Licenses'), findsNothing);
  });

  test('AppStrings.resolveLocales nutzt vollständige Präferenzliste mit Fallback en', () {
    expect(
      AppStrings.resolveLocales(AppLanguage.system, const <Locale>[
        Locale('fr', 'FR'),
        Locale('de', 'AT'),
      ]).languageCode,
      'de',
    );
    expect(
      AppStrings.resolveLocales(AppLanguage.system, const <Locale>[
        Locale('en', 'GB'),
        Locale('de', 'DE'),
      ]).languageCode,
      'en',
    );
    expect(
      AppStrings.resolveLocales(AppLanguage.system, const <Locale>[
        Locale('fr', 'FR'),
        Locale('es', 'ES'),
      ]).languageCode,
      'en',
    );
    expect(
      AppStrings.resolveLocales(AppLanguage.system, const <Locale>[]).languageCode,
      'en',
    );
  });

  testWidgets('AppStringsScope fällt ohne Scope auf Englisch zurück', (
    WidgetTester tester,
  ) async {
    late String resolvedCode;
    await tester.pumpWidget(
      Directionality(
        textDirection: TextDirection.ltr,
        child: Builder(
          builder: (context) {
            resolvedCode = AppStringsScope.of(context).languageCode;
            return const SizedBox.shrink();
          },
        ),
      ),
    );
    expect(resolvedCode, 'en');
  });

  testWidgets('Landingpage zeigt DE/EN Inhalte, alle 3 How-To-Schritte und alle 3 Abschluss-Buttons', (
    WidgetTester tester,
  ) async {
    tester.platformDispatcher.localesTestValue = const <Locale>[Locale('de', 'DE')];
    addTearDown(tester.platformDispatcher.clearLocalesTestValue);

    SharedPreferences.setMockInitialValues(<String, Object>{});
    final prefs = await SharedPreferences.getInstance();
    final repo = ProfileRepository(
      preferences: prefs,
      tokenStore: _FakeTokenStore(),
    );
    final appState = AppState(
      repository: repo,
      platform: _FakeTrackerPlatform(),
    );
    await appState.initialize();

    await tester.pumpWidget(
      TrackingPlatformApp(
        appState: appState,
        webViewBuilder: (context, profile) => const SizedBox.shrink(),
      ),
    );
    await tester.pumpAndSettle();

    expect(find.byKey(const Key('landing_page')), findsOneWidget);
    expect(find.byKey(const Key('landing_back_button')), findsNothing);
    expect(find.text('Willkommen bei der Tracking Platform'), findsOneWidget);
    expect(find.textContaining('https://tp.justweird.one'), findsWidgets);
    expect(find.text('Reihenfolge zur Inbetriebnahme'), findsOneWidget);
    expect(find.text('1'), findsOneWidget);
    expect(find.text('2'), findsOneWidget);
    expect(find.text('3'), findsOneWidget);
    expect(find.textContaining('Server-URL in der App eintragen'), findsOneWidget);
    expect(find.textContaining('Auf dem Server manuell ein Konto registrieren'), findsOneWidget);
    expect(find.textContaining('Auf dem Server ein Gerät anlegen'), findsOneWidget);

    final scrollable = find.byType(Scrollable).first;
    await tester.scrollUntilVisible(find.byKey(const Key('landing_close_button')), 200.0, scrollable: scrollable);
    await tester.pumpAndSettle();
    expect(find.byKey(const Key('landing_setup_custom_button')), findsOneWidget);
    expect(find.byKey(const Key('landing_setup_hosted_button')), findsOneWidget);
    expect(find.byKey(const Key('landing_close_button')), findsOneWidget);
    expect(find.text('Landingpage schließen'), findsOneWidget);

    // Über das AppBar-Sprachmenü auf Englisch umschalten
    await tester.tap(find.byKey(const Key('landing_language_menu')));
    await tester.pumpAndSettle();
    await tester.tap(find.byKey(const Key('landing_lang_en')));
    await tester.pumpAndSettle();

    expect(find.text('Close landing page'), findsOneWidget);
    await tester.scrollUntilVisible(find.text('Welcome to Tracking Platform'), -200.0, scrollable: scrollable);
    await tester.pumpAndSettle();
    expect(find.text('Welcome to Tracking Platform'), findsOneWidget);
    expect(find.text('Setup steps'), findsOneWidget);
  });

  testWidgets('Landingpage Option b öffnet Server-Dialog mit vorbefülltem https://tp.justweird.one', (
    WidgetTester tester,
  ) async {
    tester.platformDispatcher.localesTestValue = const <Locale>[Locale('de', 'DE')];
    addTearDown(tester.platformDispatcher.clearLocalesTestValue);

    SharedPreferences.setMockInitialValues(<String, Object>{});
    final prefs = await SharedPreferences.getInstance();
    final repo = ProfileRepository(
      preferences: prefs,
      tokenStore: _FakeTokenStore(),
    );
    final appState = AppState(
      repository: repo,
      platform: _FakeTrackerPlatform(),
    );
    await appState.initialize();

    await tester.pumpWidget(
      TrackingPlatformApp(
        appState: appState,
        webViewBuilder: (context, profile) => const SizedBox.shrink(),
      ),
    );
    await tester.pumpAndSettle();

    await _tapLandingAction(tester, const Key('landing_setup_hosted_button'));

    expect(find.byKey(const Key('landing_page')), findsNothing);
    final urlField = tester.widget<TextField>(
      find.descendant(
        of: find.byKey(const Key('profile_url_field')),
        matching: find.byType(TextField),
      ),
    );
    expect(urlField.controller?.text, 'https://tp.justweird.one');

    final tokenField = tester.widget<TextField>(
      find.descendant(
        of: find.byKey(const Key('profile_token_field')),
        matching: find.byType(TextField),
      ),
    );
    final generatedToken = tokenField.controller?.text ?? '';
    expect(ServerProfile.isValidTokenFormat(generatedToken), isTrue);

    final copyButton = tester.widget<IconButton>(
      find.byKey(const Key('copy_token_button')),
    );
    expect(copyButton.onPressed, isNotNull);
    expect(
      find.text(
        'Neues Token erzeugt. Tippe auf Speichern, um es zu übernehmen.',
      ),
      findsOneWidget,
    );

    await tester.tap(find.byKey(const Key('save_profile_button')));
    await tester.pumpAndSettle();

    expect(appState.activeProfile?.serverUrl, 'https://tp.justweird.one');
    expect(
      await repo.getToken(appState.activeProfile!.id),
      generatedToken,
    );
    expect(find.text('https://tp.justweird.one'), findsOneWidget);
  });

  testWidgets('Landingpage Option a öffnet Server-Dialog mit leerer URL und automatisch erzeugtem Token', (
    WidgetTester tester,
  ) async {
    tester.platformDispatcher.localesTestValue = const <Locale>[Locale('de', 'DE')];
    addTearDown(tester.platformDispatcher.clearLocalesTestValue);

    SharedPreferences.setMockInitialValues(<String, Object>{});
    final prefs = await SharedPreferences.getInstance();
    final repo = ProfileRepository(
      preferences: prefs,
      tokenStore: _FakeTokenStore(),
    );
    final appState = AppState(
      repository: repo,
      platform: _FakeTrackerPlatform(),
    );
    await appState.initialize();

    await tester.pumpWidget(
      TrackingPlatformApp(
        appState: appState,
        webViewBuilder: (context, profile) => const SizedBox.shrink(),
      ),
    );
    await tester.pumpAndSettle();

    await _tapLandingAction(tester, const Key('landing_setup_custom_button'));

    expect(find.byKey(const Key('landing_page')), findsNothing);
    final urlField = tester.widget<TextField>(
      find.descendant(
        of: find.byKey(const Key('profile_url_field')),
        matching: find.byType(TextField),
      ),
    );
    expect(urlField.controller?.text, '');

    final tokenField = tester.widget<TextField>(
      find.descendant(
        of: find.byKey(const Key('profile_token_field')),
        matching: find.byType(TextField),
      ),
    );
    final generatedToken = tokenField.controller?.text ?? '';
    expect(ServerProfile.isValidTokenFormat(generatedToken), isTrue);

    final copyButton = tester.widget<IconButton>(
      find.byKey(const Key('copy_token_button')),
    );
    expect(copyButton.onPressed, isNotNull);
    expect(
      find.text(
        'Neues Token erzeugt. Tippe auf Speichern, um es zu übernehmen.',
      ),
      findsOneWidget,
    );

    await tester.enterText(
      find.byKey(const Key('profile_url_field')),
      'https://custom.example.org',
    );
    await tester.tap(find.byKey(const Key('save_profile_button')));
    await tester.pumpAndSettle();

    expect(appState.activeProfile?.serverUrl, 'https://custom.example.org');
    expect(
      await repo.getToken(appState.activeProfile!.id),
      generatedToken,
    );
    expect(find.text('https://custom.example.org'), findsOneWidget);
  });

  testWidgets('Wiederaufruf der Landingpage behält bestehendes Token bei Klick auf Option a', (
    WidgetTester tester,
  ) async {
    tester.platformDispatcher.localesTestValue = const <Locale>[Locale('de', 'DE')];
    addTearDown(tester.platformDispatcher.clearLocalesTestValue);

    const existingToken = 'dvt_ABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789abcde';
    SharedPreferences.setMockInitialValues(<String, Object>{});
    final prefs = await SharedPreferences.getInstance();
    final repo = ProfileRepository(
      preferences: prefs,
      tokenStore: _FakeTokenStore(),
    );
    await repo.saveProfile(
      ServerProfile(id: 'p1', serverUrl: 'https://example.org'),
      newToken: existingToken,
    );
    final appState = AppState(
      repository: repo,
      platform: _FakeTrackerPlatform(),
    );
    await appState.initialize();

    await tester.pumpWidget(
      TrackingPlatformApp(
        appState: appState,
        webViewBuilder: (context, profile) => const SizedBox.shrink(),
      ),
    );
    await tester.pumpAndSettle();

    await tester.tap(find.text('Einstellungen'));
    await tester.pumpAndSettle();

    final openButton = find.byKey(const Key('open_landing_page_button'));
    await tester.scrollUntilVisible(
      openButton,
      200.0,
      scrollable: find.byType(Scrollable).first,
    );
    await tester.pumpAndSettle();
    await tester.tap(openButton);
    await tester.pumpAndSettle();

    await _tapLandingAction(tester, const Key('landing_setup_custom_button'));

    final tokenField = tester.widget<TextField>(
      find.descendant(
        of: find.byKey(const Key('profile_token_field')),
        matching: find.byType(TextField),
      ),
    );
    expect(tokenField.controller?.text, existingToken);
    expect(
      find.text(
        'Neues Token erzeugt. Tippe auf Speichern, um es zu übernehmen.',
      ),
      findsNothing,
    );
  });

  testWidgets('Einstellungen zeigt App-Info-Hinweis bei eingeschränkter Akku-Optimierung', (
    WidgetTester tester,
  ) async {
    tester.platformDispatcher.localesTestValue = const <Locale>[Locale('de', 'DE')];
    addTearDown(tester.platformDispatcher.clearLocalesTestValue);

    SharedPreferences.setMockInitialValues(<String, Object>{});
    final prefs = await SharedPreferences.getInstance();
    final repo = ProfileRepository(
      preferences: prefs,
      tokenStore: _FakeTokenStore(),
    );
    await repo.saveProfile(
      ServerProfile(id: 'p1', serverUrl: 'https://example.org'),
      newToken: 'dvt_ABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789abcde',
    );
    final platform = _FakeTrackerPlatform()
      ..currentPerms = const PermissionsStatus(
        fineLocation: true,
        coarseLocation: true,
        backgroundLocation: true,
        notifications: true,
        batteryOptimizationIgnored: false,
        androidSdkInt: 35,
      );
    final appState = AppState(
      repository: repo,
      platform: platform,
    );
    await appState.initialize();

    await tester.pumpWidget(
      TrackingPlatformApp(
        appState: appState,
        webViewBuilder: (context, profile) => const SizedBox.shrink(),
      ),
    );
    await tester.pumpAndSettle();

    await tester.tap(find.text('Einstellungen'));
    await tester.pumpAndSettle();

    const hintText = 'Eingeschränkt (App-Info → Akku → Uneingeschränkt)';
    await tester.scrollUntilVisible(
      find.text(hintText),
      200.0,
      scrollable: find.byType(Scrollable).first,
    );
    await tester.pumpAndSettle();

    expect(find.text(hintText), findsOneWidget);
  });

  testWidgets('Wiederaufruf der Landingpage aus Einstellungen liegt oberhalb von About und kehrt zurück', (
    WidgetTester tester,
  ) async {
    tester.platformDispatcher.localesTestValue = const <Locale>[Locale('de', 'DE')];
    addTearDown(tester.platformDispatcher.clearLocalesTestValue);

    SharedPreferences.setMockInitialValues(<String, Object>{});
    final prefs = await SharedPreferences.getInstance();
    final repo = ProfileRepository(
      preferences: prefs,
      tokenStore: _FakeTokenStore(),
    );
    await repo.saveProfile(
      ServerProfile(id: 'p1', serverUrl: 'https://example.org'),
      newToken: 'dvt_ABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789abcde',
    );
    final appState = AppState(
      repository: repo,
      platform: _FakeTrackerPlatform(),
    );
    await appState.initialize();

    await tester.pumpWidget(
      TrackingPlatformApp(
        appState: appState,
        webViewBuilder: (context, profile) => const SizedBox.shrink(),
      ),
    );
    await tester.pumpAndSettle();

    // Bestehendes Profil -> Start direkt in den Tabs ohne Landingpage
    expect(find.byKey(const Key('landing_page')), findsNothing);
    await tester.tap(find.text('Einstellungen'));
    await tester.pumpAndSettle();

    final openButton = find.byKey(const Key('open_landing_page_button'));
    final aboutHeading = find.text('Über JustWeird Tracking Platform');
    await tester.scrollUntilVisible(
      aboutHeading,
      200.0,
      scrollable: find.byType(Scrollable).first,
    );
    await tester.pumpAndSettle();

    expect(openButton, findsOneWidget);
    expect(aboutHeading, findsOneWidget);
    expect(
      tester.getTopLeft(openButton).dy,
      lessThan(tester.getTopLeft(aboutHeading).dy),
    );

    await tester.tap(openButton);
    await tester.pumpAndSettle();

    expect(find.byKey(const Key('landing_page')), findsOneWidget);
    expect(find.byKey(const Key('landing_back_button')), findsOneWidget);

    // Zurück-Button führt zurück zu den Einstellungen
    await tester.tap(find.byKey(const Key('landing_back_button')));
    await tester.pumpAndSettle();
    expect(find.byKey(const Key('landing_page')), findsNothing);
    expect(find.text('Server-Verbindung'), findsOneWidget);
    await tester.scrollUntilVisible(
      aboutHeading,
      200.0,
      scrollable: find.byType(Scrollable).first,
    );
    await tester.pumpAndSettle();
    expect(aboutHeading, findsOneWidget);

    // Erneut öffnen und über Option c schließen -> ebenfalls zurück zu Einstellungen
    await tester.tap(openButton);
    await tester.pumpAndSettle();
    await _tapLandingAction(tester, const Key('landing_close_button'));
    expect(find.byKey(const Key('landing_page')), findsNothing);
    expect(find.text('Server-Verbindung'), findsOneWidget);
    await tester.scrollUntilVisible(
      aboutHeading,
      200.0,
      scrollable: find.byType(Scrollable).first,
    );
    await tester.pumpAndSettle();
    expect(aboutHeading, findsOneWidget);
  });
}
