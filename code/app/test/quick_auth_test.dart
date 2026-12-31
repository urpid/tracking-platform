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

  @override
  Stream<TrackerStatus> get statusStream => _controller.stream;

  @override
  Future<PermissionsStatus> getPermissionsStatus() async =>
      const PermissionsStatus.unknown();

  @override
  Future<TrackerStatus> getStatus() async => const TrackerStatus.empty();

  @override
  Future<TrackerStatus> startTracking(
    ServerProfile profile,
    String deviceToken,
  ) async =>
      const TrackerStatus.empty();

  @override
  Future<TrackerStatus> stopTracking() async => const TrackerStatus.empty();

  @override
  Future<TrackerStatus> flushNow() async => const TrackerStatus.empty();

  @override
  Future<TrackerStatus> updateConfig(
    ServerProfile profile,
    String deviceToken,
  ) async =>
      const TrackerStatus.empty();

  @override
  Future<void> setAppLanguage(String languageKey) async {}

  @override
  Future<void> openAppSettings() async {}

  @override
  Future<PermissionsStatus> requestBackgroundLocationPermission() async =>
      const PermissionsStatus.unknown();

  @override
  Future<PermissionsStatus> requestBatteryOptimizationExemption() async =>
      const PermissionsStatus.unknown();

  @override
  Future<PermissionsStatus> requestForegroundLocationPermission() async =>
      const PermissionsStatus.unknown();

  @override
  Future<PermissionsStatus> requestNotificationPermission() async =>
      const PermissionsStatus.unknown();
}

class _FakeQuickAuthApi implements QuickAuthApi {
  String nextStatus = 'pending_verification';
  final List<Map<String, dynamic>> submissions = <Map<String, dynamic>>[];

  @override
  Future<BackendSetupInfo> fetchSetupInfo(
    String serverUrl, {
    required String locale,
  }) async {
    return BackendSetupInfo(
      locale: locale,
      termsVersion: '1.5',
      privacyVersion: '2.3',
      termsUrl: '$serverUrl/index.php?route=${locale == 'de' ? 'de/agb' : 'en/terms'}',
      privacyUrl:
          '$serverUrl/index.php?route=${locale == 'de' ? 'de/datenschutz' : 'en/privacy'}',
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
    return QuickAuthResult(
      status: nextStatus,
      deviceId: 'dev_test123',
      deviceName: deviceName,
      session: const QuickAuthSessionCookies(
        cookieName: 'tracking_session',
        cookieValue: 'ses_test_token',
        activityCookieName: 'tracking_session_activity',
        activityCookieValue: '123.sig',
        cookiePath: '/',
        secure: true,
        sameSite: 'Lax',
      ),
    );
  }
}

void main() {
  testWidgets(
    '1-Click-Setup button sits above existing setup buttons and generates a fresh token on each open',
    (tester) async {
      SharedPreferences.setMockInitialValues(<String, Object>{});
      final prefs = await SharedPreferences.getInstance();
      final tokenStore = _MemTokenStore();
      final appState = AppState(
        repository: ProfileRepository(preferences: prefs, tokenStore: tokenStore),
        platform: _NoopTrackerPlatform(),
      );
      await appState.initialize();
      await appState.setAppLanguage(AppLanguage.de);

      final api = _FakeQuickAuthApi();
      final generatedTokens = <String>[];
      final openedUrls = <String>[];
      QuickAuthSessionCookies? appliedCookies;

      await tester.pumpWidget(
        TrackingPlatformApp(
          appState: appState,
          quickAuthApi: api,
          onQuickAuthTokenGenerated: generatedTokens.add,
          onOpenLegalUrl: (_, url, _) async => openedUrls.add(url),
          onApplySessionCookies: (_, cookies) async => appliedCookies = cookies,
          webViewBuilder: (_, profile) => Text('WEBVIEW:${profile.serverUrl}'),
        ),
      );
      await tester.pumpAndSettle();

      final scrollable = find.byType(Scrollable).first;
      await tester.scrollUntilVisible(
        find.byKey(const Key('landing_setup_hosted_button')),
        200.0,
        scrollable: scrollable,
      );
      final quickAuthRect = tester.getRect(
        find.byKey(const Key('landing_quick_auth_button')),
      );
      final customRect = tester.getRect(
        find.byKey(const Key('landing_setup_custom_button')),
      );
      final hostedRect = tester.getRect(
        find.byKey(const Key('landing_setup_hosted_button')),
      );
      expect(quickAuthRect.top, lessThan(customRect.top));
      expect(customRect.top, lessThan(hostedRect.top));

      // First open generates a token, back out, second open generates a DIFFERENT token.
      await tester.ensureVisible(find.byKey(const Key('landing_quick_auth_button')));
      await tester.pumpAndSettle();
      await tester.tap(find.byKey(const Key('landing_quick_auth_button')));
      await tester.pumpAndSettle();
      expect(generatedTokens, hasLength(1));
      expect(ServerProfile.isValidTokenFormat(generatedTokens[0]), isTrue);

      await tester.tap(find.byType(BackButton));
      await tester.pumpAndSettle();
      await tester.ensureVisible(find.byKey(const Key('landing_quick_auth_button')));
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

      // Legal links open dynamic backend URLs from setup-info.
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
      expect(openedUrls, <String>[
        '${ServerProfile.hostedPlatformUrl}/index.php?route=de/agb',
        '${ServerProfile.hostedPlatformUrl}/index.php?route=de/datenschutz',
      ]);

      // Submit (Variant A): saves profile + fresh token + cookies, lands directly on Backend tab.
      await tester.enterText(
        find.byKey(const Key('quick_auth_email_field')),
        'user@example.test',
      );
      await tester.enterText(passwordFieldFinder, 'secret123');
      await tester.ensureVisible(find.byKey(const Key('quick_auth_legal_checkbox')));
      await tester.pumpAndSettle();
      await tester.tap(find.byKey(const Key('quick_auth_legal_checkbox')));
      await tester.pump();
      await tester.ensureVisible(find.byKey(const Key('quick_auth_submit_button')));
      await tester.pumpAndSettle();
      await tester.tap(find.byKey(const Key('quick_auth_submit_button')));
      await tester.pumpAndSettle();

      expect(api.submissions, hasLength(1));
      expect(api.submissions[0]['deviceToken'], generatedTokens[1]);
      expect(api.submissions[0]['termsVersion'], '1.5');
      expect(api.submissions[0]['privacyVersion'], '2.3');
      expect(appliedCookies?.cookieValue, 'ses_test_token');
      expect(
        find.text('WEBVIEW:${ServerProfile.hostedPlatformUrl}'),
        findsOneWidget,
      );
    },
  );

  testWidgets(
    '1-Click-Setup active login saves profile, token, and cookies and lands directly on Backend tab',
    (tester) async {
      SharedPreferences.setMockInitialValues(<String, Object>{});
      final prefs = await SharedPreferences.getInstance();
      final tokenStore = _MemTokenStore();
      final appState = AppState(
        repository: ProfileRepository(preferences: prefs, tokenStore: tokenStore),
        platform: _NoopTrackerPlatform(),
      );
      await appState.initialize();
      await appState.setAppLanguage(AppLanguage.de);

      final api = _FakeQuickAuthApi()..nextStatus = 'active';
      final generatedTokens = <String>[];
      QuickAuthSessionCookies? appliedCookies;

      await tester.pumpWidget(
        TrackingPlatformApp(
          appState: appState,
          quickAuthApi: api,
          onQuickAuthTokenGenerated: generatedTokens.add,
          onApplySessionCookies: (_, cookies) async => appliedCookies = cookies,
          webViewBuilder: (_, profile) => Text('WEBVIEW:${profile.serverUrl}'),
        ),
      );
      await tester.pumpAndSettle();

      final scrollable = find.byType(Scrollable).first;
      await tester.scrollUntilVisible(
        find.byKey(const Key('landing_quick_auth_button')),
        200.0,
        scrollable: scrollable,
      );
      await tester.ensureVisible(find.byKey(const Key('landing_quick_auth_button')));
      await tester.pumpAndSettle();
      await tester.tap(find.byKey(const Key('landing_quick_auth_button')));
      await tester.pumpAndSettle();

      expect(generatedTokens, hasLength(1));
      await tester.enterText(
        find.byKey(const Key('quick_auth_email_field')),
        'active@example.test',
      );
      await tester.enterText(
        find.byKey(const Key('quick_auth_password_field')),
        'correctpass1',
      );
      await tester.ensureVisible(find.byKey(const Key('quick_auth_legal_checkbox')));
      await tester.pumpAndSettle();
      await tester.tap(find.byKey(const Key('quick_auth_legal_checkbox')));
      await tester.pump();
      await tester.ensureVisible(find.byKey(const Key('quick_auth_submit_button')));
      await tester.pumpAndSettle();
      await tester.tap(find.byKey(const Key('quick_auth_submit_button')));
      await tester.pumpAndSettle();

      expect(api.submissions, hasLength(1));
      expect(api.submissions[0]['deviceToken'], generatedTokens[0]);
      expect(appState.activeProfile?.serverUrl, ServerProfile.hostedPlatformUrl);
      expect(await appState.getToken(appState.activeProfile!.id), generatedTokens[0]);
      expect(appliedCookies?.cookieValue, 'ses_test_token');
      expect(find.byKey(const Key('quick_auth_page')), findsNothing);
      expect(
        find.text('WEBVIEW:${ServerProfile.hostedPlatformUrl}'),
        findsOneWidget,
      );
    },
  );
}
