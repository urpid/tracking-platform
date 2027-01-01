import 'dart:async';

import 'package:flutter/gestures.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:shared_preferences/shared_preferences.dart';
import 'package:trackingplatform/app.dart';
import 'package:trackingplatform/core/i18n/app_strings.dart';
import 'package:trackingplatform/core/models/permissions_status.dart';
import 'package:trackingplatform/core/models/server_profile.dart';
import 'package:trackingplatform/core/models/tracker_status.dart';
import 'package:trackingplatform/core/network/quick_auth_client.dart';
import 'package:trackingplatform/core/platform/tracker_platform.dart';
import 'package:trackingplatform/core/state/app_state.dart';
import 'package:trackingplatform/core/storage/profile_repository.dart';
import 'package:trackingplatform/features/backend/backend_tab.dart';
import 'package:trackingplatform/features/landing/quick_auth_page.dart';

class _MemTokenStore implements SecureTokenStore {
  final Map<String, String> values = <String, String>{};

  @override
  Future<void> delete(String key) async => values.remove(key);

  @override
  Future<String?> read(String key) async => values[key];

  @override
  Future<void> write(String key, String value) async => values[key] = value;
}

class _NoopTrackerPlatform implements TrackerPlatformApi {
  final StreamController<TrackerStatus> _controller =
      StreamController<TrackerStatus>.broadcast();

  TrackerStatus status = const TrackerStatus.empty();
  int stopTrackingCalls = 0;
  String? lastCookieUrl;
  List<String>? lastCookieHeaders;

  @override
  Stream<TrackerStatus> get statusStream => _controller.stream;

  @override
  Future<PermissionsStatus> getPermissionsStatus() async =>
      const PermissionsStatus(
        fineLocation: true,
        coarseLocation: true,
        backgroundLocation: true,
        notifications: true,
        batteryOptimizationIgnored: true,
        androidSdkInt: 35,
      );

  @override
  Future<TrackerStatus> getStatus() async => status;

  @override
  Future<TrackerStatus> startTracking(
    ServerProfile profile,
    String deviceToken,
  ) async {
    status = status.copyWith(
      isRunning: true,
      activeProfileId: profile.id,
    );
    _controller.add(status);
    return status;
  }

  @override
  Future<TrackerStatus> stopTracking() async {
    stopTrackingCalls++;
    status = status.copyWith(isRunning: false);
    _controller.add(status);
    return status;
  }

  @override
  Future<TrackerStatus> flushNow() async => status;

  @override
  Future<TrackerStatus> updateConfig(
    ServerProfile profile,
    String deviceToken,
  ) async {
    status = status.copyWith(activeProfileId: profile.id);
    return status;
  }

  @override
  Future<void> setAppLanguage(String languageKey) async {}

  @override
  Future<void> openAppSettings() async {}

  @override
  Future<bool> setWebViewCookies(
    String url,
    List<String> cookieHeaders,
  ) async {
    lastCookieUrl = url;
    lastCookieHeaders = List<String>.from(cookieHeaders);
    return true;
  }

  @override
  Future<PermissionsStatus> requestBackgroundLocationPermission() async =>
      getPermissionsStatus();

  @override
  Future<PermissionsStatus> requestBatteryOptimizationExemption() async =>
      getPermissionsStatus();

  @override
  Future<PermissionsStatus> requestForegroundLocationPermission() async =>
      getPermissionsStatus();

  @override
  Future<PermissionsStatus> requestNotificationPermission() async =>
      getPermissionsStatus();
}

class _FakeQuickAuthApi implements QuickAuthApi {
  String nextStatus = 'pending_verification';
  String? imprintUrl;
  QuickAuthException? throwOnceOnSubmit;
  final List<String> fetchedServers = <String>[];
  final List<Map<String, dynamic>> submissions = <Map<String, dynamic>>[];

  @override
  Future<BackendSetupInfo> fetchSetupInfo(
    String serverUrl, {
    required String locale,
  }) async {
    fetchedServers.add(serverUrl);
    return BackendSetupInfo(
      locale: locale,
      termsVersion: '1.5',
      privacyVersion: '2.3',
      termsUrl:
          '$serverUrl/index.php?route=${locale == 'de' ? 'de/agb' : 'en/terms'}',
      privacyUrl:
          '$serverUrl/index.php?route=${locale == 'de' ? 'de/datenschutz' : 'en/privacy'}',
      imprintUrl: imprintUrl,
      minPasswordLength: 8,
    );
  }

  @override
  Future<QuickAuthResult> submitQuickAuth({
    required String serverUrl,
    required String email,
    required String password,
    required bool acceptedLegal,
    required String termsVersion,
    required String privacyVersion,
    required String locale,
    required String deviceToken,
    required String deviceName,
  }) async {
    submissions.add(<String, dynamic>{
      'serverUrl': serverUrl,
      'email': email,
      'password': password,
      'acceptedLegal': acceptedLegal,
      'termsVersion': termsVersion,
      'privacyVersion': privacyVersion,
      'locale': locale,
      'deviceToken': deviceToken,
      'deviceName': deviceName,
    });
    final pendingError = throwOnceOnSubmit;
    if (pendingError != null) {
      throwOnceOnSubmit = null;
      throw pendingError;
    }
    return QuickAuthResult(
      status: nextStatus,
      deviceId: 'dev_test123',
      deviceName: deviceName,
      session: const QuickAuthSessionCookies(
        cookieName: 'tracking_session',
        cookieValue: 'ses_test_token',
        activityCookieName: 'tracking_session_activity',
        activityCookieValue: '123.sig',
        activityMaxAge: 604800,
        cookiePath: '/',
        secure: true,
        httpOnly: true,
        sameSite: 'Lax',
      ),
    );
  }
}

void main() {
  testWidgets(
    '1-Click-Setup button sits above existing setup buttons, generates fresh token per open, and triggers pending check only after pending_verification',
    (tester) async {
      SharedPreferences.setMockInitialValues(<String, Object>{});
      final prefs = await SharedPreferences.getInstance();
      final tokenStore = _MemTokenStore();
      final platform = _NoopTrackerPlatform();
      final appState = AppState(
        repository: ProfileRepository(preferences: prefs, tokenStore: tokenStore),
        platform: platform,
      );
      await appState.initialize();
      await appState.setAppLanguage(AppLanguage.de);

      final api = _FakeQuickAuthApi()
        ..imprintUrl = '${ServerProfile.hostedPlatformUrl}/index.php?route=de/impressum';
      final generatedTokens = <String>[];
      final openedUrls = <String>[];
      int pendingSessionChecks = 0;

      await tester.pumpWidget(
        TrackingPlatformApp(
          appState: appState,
          quickAuthApi: api,
          onQuickAuthTokenGenerated: generatedTokens.add,
          onOpenLegalUrl: (_, url, _) async => openedUrls.add(url),
          onPendingSessionCheckTriggered: () => pendingSessionChecks++,
          webViewBuilder: (_, profile) => Text('WEBVIEW:${profile.serverUrl}'),
        ),
      );
      await tester.pumpAndSettle();

      final scrollable = find.byType(Scrollable).first;
      await tester.scrollUntilVisible(
        find.byKey(const Key('landing_setup_custom_button')),
        200.0,
        scrollable: scrollable,
      );
      final quickAuthRect = tester.getRect(
        find.byKey(const Key('landing_quick_auth_button')),
      );
      final customRect = tester.getRect(
        find.byKey(const Key('landing_setup_custom_button')),
      );
      expect(quickAuthRect.top, lessThan(customRect.top));
      expect(
        find.byKey(const Key('landing_setup_hosted_button')),
        findsNothing,
      );

      // First open generates a token, back out, second open generates a DIFFERENT token.
      await tester.ensureVisible(
        find.byKey(const Key('landing_quick_auth_button')),
      );
      await tester.pumpAndSettle();
      await tester.tap(find.byKey(const Key('landing_quick_auth_button')));
      await tester.pumpAndSettle();
      expect(generatedTokens, hasLength(1));
      expect(ServerProfile.isValidTokenFormat(generatedTokens[0]), isTrue);

      await tester.tap(find.byType(BackButton));
      await tester.pumpAndSettle();
      await tester.ensureVisible(
        find.byKey(const Key('landing_quick_auth_button')),
      );
      await tester.pumpAndSettle();
      await tester.tap(find.byKey(const Key('landing_quick_auth_button')));
      await tester.pumpAndSettle();
      expect(generatedTokens, hasLength(2));
      expect(generatedTokens[1], isNot(generatedTokens[0]));

      // Single password field (no repeat field) with show/hide toggle.
      final passwordFieldFinder = find.byKey(
        const Key('quick_auth_password_field'),
      );
      expect(passwordFieldFinder, findsOneWidget);
      expect(find.byType(TextField), findsNWidgets(2));
      expect(tester.widget<TextField>(passwordFieldFinder).obscureText, isTrue);

      await tester.tap(find.byKey(const Key('quick_auth_toggle_password')));
      await tester.pump();
      expect(
        tester.widget<TextField>(passwordFieldFinder).obscureText,
        isFalse,
      );

      // Legal links + optional imprint link open dynamic backend URLs from setup-info.
      final legalTile = tester.widget<CheckboxListTile>(
        find.byKey(const Key('quick_auth_legal_checkbox')),
      );
      final legalText = legalTile.title as Text;
      final rootSpan = legalText.textSpan! as TextSpan;
      final linkSpans = rootSpan.children!
          .whereType<TextSpan>()
          .where((span) => span.recognizer is TapGestureRecognizer)
          .toList();
      expect(linkSpans, hasLength(2));
      (linkSpans[0].recognizer! as TapGestureRecognizer).onTap?.call();
      (linkSpans[1].recognizer! as TapGestureRecognizer).onTap?.call();
      await tester.ensureVisible(
        find.byKey(const Key('quick_auth_imprint_link')),
      );
      await tester.pumpAndSettle();
      await tester.tap(find.byKey(const Key('quick_auth_imprint_link')));
      await tester.pumpAndSettle();
      expect(openedUrls, <String>[
        '${ServerProfile.hostedPlatformUrl}/index.php?route=de/agb',
        '${ServerProfile.hostedPlatformUrl}/index.php?route=de/datenschutz',
        '${ServerProfile.hostedPlatformUrl}/index.php?route=de/impressum',
      ]);

      // Submit (pending_verification): sets native cookies and shows verification notice before closing to Settings tab.
      await tester.enterText(
        find.byKey(const Key('quick_auth_email_field')),
        'user@example.test',
      );
      await tester.enterText(passwordFieldFinder, 'secret123');
      await tester.ensureVisible(
        find.byKey(const Key('quick_auth_legal_checkbox')),
      );
      await tester.pumpAndSettle();
      await tester.tap(find.byKey(const Key('quick_auth_legal_checkbox')));
      await tester.pump();
      await tester.ensureVisible(
        find.byKey(const Key('quick_auth_submit_button')),
      );
      await tester.pumpAndSettle();
      await tester.tap(find.byKey(const Key('quick_auth_submit_button')));
      await tester.pumpAndSettle();

      expect(api.submissions, hasLength(1));
      expect(api.submissions[0]['deviceToken'], generatedTokens[1]);
      expect(platform.lastCookieUrl, '${ServerProfile.hostedPlatformUrl}/');
      expect(platform.lastCookieHeaders, <String>[
        'tracking_session=ses_test_token; Path=/; HttpOnly; SameSite=Lax; Secure',
        'tracking_session_activity=123.sig; Max-Age=604800; Path=/; HttpOnly; SameSite=Lax; Secure',
      ]);

      // Verification notice dialog is shown before closing QuickAuthPage/LandingPage; barrier tap cannot dismiss it.
      expect(
        find.byKey(const Key('quick_auth_pending_notice_dialog')),
        findsOneWidget,
      );
      expect(find.text('E-Mail-Adresse bestätigen'), findsOneWidget);
      expect(find.textContaining('noch nicht bestätigt'), findsOneWidget);
      expect(find.byKey(const Key('quick_auth_page')), findsOneWidget);

      await tester.tapAt(const Offset(10, 10));
      await tester.pumpAndSettle();
      expect(
        find.byKey(const Key('quick_auth_pending_notice_dialog')),
        findsOneWidget,
      );

      await tester.tap(
        find.byKey(const Key('quick_auth_pending_notice_ok_button')),
      );
      await tester.pumpAndSettle();

      // Now QuickAuthPage & LandingPage are closed and user lands on Settings tab (index 2) to grant permissions.
      expect(find.byKey(const Key('quick_auth_page')), findsNothing);
      expect(find.byKey(const Key('landing_page')), findsNothing);
      expect(
        tester.widget<NavigationBar>(find.byType(NavigationBar)).selectedIndex,
        2,
      );
      expect(find.text('Server-Verbindung'), findsOneWidget);

      // Because status was pending_verification, resuming and switching to Backend tab check pending session silently.
      expect(pendingSessionChecks, 0);
      tester.binding.handleAppLifecycleStateChanged(AppLifecycleState.paused);
      tester.binding.handleAppLifecycleStateChanged(AppLifecycleState.resumed);
      await tester.pump();
      expect(pendingSessionChecks, 1);

      await tester.tap(find.text('Backend'));
      await tester.pumpAndSettle();
      expect(pendingSessionChecks, 2);
      expect(
        find.text('WEBVIEW:${ServerProfile.hostedPlatformUrl}'),
        findsOneWidget,
      );
    },
  );

  testWidgets(
    'Normal manual profile & active 1-Click-Setup NEVER trigger WebView session check on AppLifecycleState.resumed (Password Manager regression)',
    (tester) async {
      SharedPreferences.setMockInitialValues(<String, Object>{});
      final prefs = await SharedPreferences.getInstance();
      final tokenStore = _MemTokenStore();
      final platform = _NoopTrackerPlatform();
      final appState = AppState(
        repository: ProfileRepository(preferences: prefs, tokenStore: tokenStore),
        platform: platform,
      );
      // Pre-existing manual profile (like a user logging in via password manager in WebView).
      final existingProfile = ServerProfile(
        id: 'prof_manual_1',
        serverUrl: 'https://custom.example.test',
        intervalSeconds: 15,
        uploadIntervalSeconds: 120,
        maxAccuracyMeters: 25,
        warmupSeconds: 5,
        autoStartOnBoot: false,
      );
      await appState.saveProfile(
        existingProfile,
        newToken: ServerProfile.generateDeviceToken(),
      );
      await appState.initialize();
      await appState.setAppLanguage(AppLanguage.de);
      await appState.startTracking();
      expect(appState.trackerStatus.isRunning, isTrue);

      final api = _FakeQuickAuthApi()
        ..nextStatus = 'active'
        ..throwOnceOnSubmit = const QuickAuthException(
          'token_already_registered',
          409,
        );
      final generatedTokens = <String>[];
      int pendingSessionChecks = 0;

      await tester.pumpWidget(
        TrackingPlatformApp(
          appState: appState,
          quickAuthApi: api,
          onQuickAuthTokenGenerated: generatedTokens.add,
          onPendingSessionCheckTriggered: () => pendingSessionChecks++,
          webViewBuilder: (_, profile) => Text('WEBVIEW:${profile.serverUrl}'),
        ),
      );
      await tester.pumpAndSettle();

      // Simulate Password Manager overlay pause -> resume during normal WebView login: ZERO checks!
      tester.binding.handleAppLifecycleStateChanged(AppLifecycleState.paused);
      tester.binding.handleAppLifecycleStateChanged(AppLifecycleState.resumed);
      await tester.pump();
      expect(pendingSessionChecks, 0);

      // Open Settings -> Startseite -> 1-Click-Setup: prefills existing custom server URL!
      await tester.tap(find.text('Einstellungen'));
      await tester.pumpAndSettle();
      await tester.scrollUntilVisible(
        find.byKey(const Key('open_landing_page_button')),
        200.0,
        scrollable: find.byType(Scrollable).first,
      );
      await tester.ensureVisible(
        find.byKey(const Key('open_landing_page_button')),
      );
      await tester.pumpAndSettle();
      await tester.tap(find.byKey(const Key('open_landing_page_button')));
      await tester.pumpAndSettle();

      final scrollable = find.byType(Scrollable).first;
      await tester.scrollUntilVisible(
        find.byKey(const Key('landing_quick_auth_button')),
        200.0,
        scrollable: scrollable,
      );
      await tester.ensureVisible(
        find.byKey(const Key('landing_quick_auth_button')),
      );
      await tester.pumpAndSettle();
      await tester.tap(find.byKey(const Key('landing_quick_auth_button')));
      await tester.pumpAndSettle();

      expect(api.fetchedServers.last, 'https://custom.example.test');
      expect(
        find.text('Server: https://custom.example.test'),
        findsOneWidget,
      );

      // Editing server URL without loading disables submit & clears checkbox; collapsing restores URL.
      await tester.tap(find.byKey(const Key('quick_auth_toggle_server_button')));
      await tester.pumpAndSettle();
      await tester.enterText(
        find.byKey(const Key('quick_auth_server_field')),
        'https://unloaded.example.test',
      );
      await tester.pump();
      final disabledSubmit = tester.widget<FilledButton>(
        find.byKey(const Key('quick_auth_submit_button')),
      );
      expect(disabledSubmit.onPressed, isNull);
      await tester.tap(find.byKey(const Key('quick_auth_toggle_server_button')));
      await tester.pumpAndSettle();
      expect(api.fetchedServers.last, 'https://custom.example.test');

      // First submit hits token_already_registered -> rotates token; second submit succeeds!
      await tester.enterText(
        find.byKey(const Key('quick_auth_email_field')),
        'active@example.test',
      );
      await tester.enterText(
        find.byKey(const Key('quick_auth_password_field')),
        'correctpass1',
      );
      await tester.ensureVisible(
        find.byKey(const Key('quick_auth_legal_checkbox')),
      );
      await tester.pumpAndSettle();
      await tester.tap(find.byKey(const Key('quick_auth_legal_checkbox')));
      await tester.pump();
      await tester.ensureVisible(
        find.byKey(const Key('quick_auth_submit_button')),
      );
      await tester.pumpAndSettle();
      await tester.tap(find.byKey(const Key('quick_auth_submit_button')));
      await tester.pumpAndSettle();

      expect(generatedTokens, hasLength(2));
      expect(generatedTokens[1], isNot(generatedTokens[0]));

      // Retry submit with rotated token -> stops running tracking, isolates profile ID, preserves custom intervals!
      await tester.tap(find.byKey(const Key('quick_auth_submit_button')));
      await tester.pumpAndSettle();

      expect(api.submissions, hasLength(2));
      expect(api.submissions[0]['deviceToken'], generatedTokens[0]);
      expect(api.submissions[1]['deviceToken'], generatedTokens[1]);
      expect(platform.stopTrackingCalls, 1);
      final savedProfile = appState.activeProfile!;
      expect(savedProfile.id, isNot(existingProfile.id));
      expect(savedProfile.serverUrl, 'https://custom.example.test');
      expect(savedProfile.intervalSeconds, 15);
      expect(savedProfile.uploadIntervalSeconds, 120);
      expect(savedProfile.maxAccuracyMeters, 25);
      expect(savedProfile.warmupSeconds, 5);
      expect(savedProfile.autoStartOnBoot, isFalse);
      expect(await appState.getToken(savedProfile.id), generatedTokens[1]);

      // Already active account skips pending-verification notice and lands directly on Settings tab (index 2).
      expect(
        find.byKey(const Key('quick_auth_pending_notice_dialog')),
        findsNothing,
      );
      expect(
        tester.widget<NavigationBar>(find.byType(NavigationBar)).selectedIndex,
        2,
      );
      expect(find.text('Server-Verbindung'), findsOneWidget);

      // Because status was 'active', AppLifecycleState.resumed and switching to Backend tab STILL do zero WebView checks!
      tester.binding.handleAppLifecycleStateChanged(AppLifecycleState.paused);
      tester.binding.handleAppLifecycleStateChanged(AppLifecycleState.resumed);
      await tester.pump();
      await tester.tap(find.text('Backend'));
      await tester.pumpAndSettle();
      expect(pendingSessionChecks, 0);
    },
  );

  test(
    'Route classifiers, legal sheet URL guard, and Set-Cookie builder handle all edge cases',
    () {
      // Intermediate root URL must NOT count as authenticated (prevents premature flag reset during redirect).
      expect(BackendTabState.isLoginRouteUrl('https://tp.justweird.one/'), isFalse);
      expect(
        BackendTabState.isAuthenticatedRouteUrl('https://tp.justweird.one/'),
        isFalse,
      );

      // Login routes (both encoded and unencoded) are detected accurately; unrelated query params do not false-match.
      expect(
        BackendTabState.isLoginRouteUrl(
          'https://tp.justweird.one/index.php?route=de%2Fanmelden',
        ),
        isTrue,
      );
      expect(
        BackendTabState.isLoginRouteUrl(
          'https://tp.justweird.one/index.php?route=en/login',
        ),
        isTrue,
      );
      expect(
        BackendTabState.isLoginRouteUrl(
          'https://tp.justweird.one/index.php?route=de%2Fgeraete&from=login',
        ),
        isFalse,
      );
      expect(
        BackendTabState.isAuthenticatedRouteUrl(
          'https://tp.justweird.one/index.php?route=de%2Fgeraete',
        ),
        isTrue,
      );
      expect(
        BackendTabState.isAuthenticatedRouteUrl(
          'https://tp.justweird.one/index.php?route=de%2Fbestaetigungslink-anfordern',
        ),
        isFalse,
      );

      // Legal sheet URL guard allows same-origin legal docs and blocks register/login/external escape links.
      const baseLegal = 'https://tp.justweird.one/index.php?route=de%2Fagb';
      expect(
        QuickAuthPage.isAllowedLegalSheetUrl(
          'https://tp.justweird.one/index.php?route=en%2Fterms&lang=en',
          baseLegal,
        ),
        isTrue,
      );
      expect(
        QuickAuthPage.isAllowedLegalSheetUrl(
          'https://tp.justweird.one/index.php?route=de%2Fdatenschutz',
          baseLegal,
        ),
        isTrue,
      );
      expect(
        QuickAuthPage.isAllowedLegalSheetUrl(
          'https://tp.justweird.one/index.php?route=de%2Fregistrieren',
          baseLegal,
        ),
        isFalse,
      );
      expect(
        QuickAuthPage.isAllowedLegalSheetUrl(
          'https://tp.justweird.one/index.php?route=de%2Fanmelden',
          baseLegal,
        ),
        isFalse,
      );
      expect(
        QuickAuthPage.isAllowedLegalSheetUrl(
          'https://evil.example.test/index.php?route=de%2Fagb',
          baseLegal,
        ),
        isFalse,
      );

      // HTTP server omits Secure attribute even if backend misconfigured secure=true; subpath target URL gets trailing slash.
      const cookies = QuickAuthSessionCookies(
        cookieName: 'tracking_session',
        cookieValue: 'ses_1',
        activityCookieName: 'tracking_session_activity',
        activityCookieValue: '100.sig',
        activityMaxAge: 3600,
        cookiePath: '/tracker/',
        secure: true,
        httpOnly: true,
        sameSite: 'Strict',
      );
      expect(
        QuickAuthSessionCookies.cookieTargetUrl('http://192.168.1.10:8080/tracker'),
        'http://192.168.1.10:8080/tracker/',
      );
      expect(cookies.buildSetCookieHeaders(isHttps: false), <String>[
        'tracking_session=ses_1; Path=/tracker/; HttpOnly; SameSite=Strict',
        'tracking_session_activity=100.sig; Max-Age=3600; Path=/tracker/; HttpOnly; SameSite=Strict',
      ]);
    },
  );
}
