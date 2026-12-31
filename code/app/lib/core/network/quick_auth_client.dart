import 'dart:async';
import 'dart:convert';
import 'dart:io';

/// Vom Backend gelieferte Setup-Metadaten (inkl. dynamischer Links auf AGB/Datenschutz).
class BackendSetupInfo {
  final String locale;
  final String termsVersion;
  final String privacyVersion;
  final String termsUrl;
  final String privacyUrl;
  final String? imprintUrl;
  final int minPasswordLength;

  const BackendSetupInfo({
    required this.locale,
    required this.termsVersion,
    required this.privacyVersion,
    required this.termsUrl,
    required this.privacyUrl,
    this.imprintUrl,
    required this.minPasswordLength,
  });

  factory BackendSetupInfo.fromJson(Map<String, dynamic> json) {
    final minLen = json['min_password_length'];
    return BackendSetupInfo(
      locale: (json['locale'] as String?) ?? 'en',
      termsVersion: (json['terms_version'] as String?) ?? '',
      privacyVersion: (json['privacy_version'] as String?) ?? '',
      termsUrl: (json['terms_url'] as String?) ?? '',
      privacyUrl: (json['privacy_url'] as String?) ?? '',
      imprintUrl: json['imprint_url'] as String?,
      minPasswordLength: minLen is int && minLen > 0 ? minLen : 8,
    );
  }
}

/// Session-Cookies aus der Quick-Auth-Antwort für die Backend-WebView.
class QuickAuthSessionCookies {
  final String cookieName;
  final String cookieValue;
  final String activityCookieName;
  final String activityCookieValue;
  final String cookiePath;
  final bool secure;
  final String sameSite;

  const QuickAuthSessionCookies({
    required this.cookieName,
    required this.cookieValue,
    required this.activityCookieName,
    required this.activityCookieValue,
    required this.cookiePath,
    required this.secure,
    required this.sameSite,
  });

  factory QuickAuthSessionCookies.fromJson(Map<String, dynamic> json) {
    return QuickAuthSessionCookies(
      cookieName: (json['cookie_name'] as String?) ?? '',
      cookieValue: (json['cookie_value'] as String?) ?? '',
      activityCookieName: (json['activity_cookie_name'] as String?) ?? '',
      activityCookieValue: (json['activity_cookie_value'] as String?) ?? '',
      cookiePath: (json['cookie_path'] as String?) ?? '/',
      secure: json['secure'] == true,
      sameSite: (json['samesite'] as String?) ?? 'Lax',
    );
  }
}

/// Ergebnis eines erfolgreichen `POST api/v1/app/quick-auth`-Aufrufs.
class QuickAuthResult {
  final String status;
  final String deviceId;
  final String deviceName;
  final QuickAuthSessionCookies session;

  const QuickAuthResult({
    required this.status,
    required this.deviceId,
    required this.deviceName,
    required this.session,
  });

  factory QuickAuthResult.fromJson(Map<String, dynamic> json) {
    final device = json['device'];
    final session = json['session'];
    if (device is! Map<String, dynamic> || session is! Map<String, dynamic>) {
      throw const QuickAuthException('server_error', 500);
    }
    return QuickAuthResult(
      status: (json['status'] as String?) ?? 'pending_verification',
      deviceId: (device['id'] as String?) ?? '',
      deviceName: (device['name'] as String?) ?? '',
      session: QuickAuthSessionCookies.fromJson(session),
    );
  }
}

/// Strukturierter Fehler bei `setup-info` oder `quick-auth`.
class QuickAuthException implements Exception {
  final String code;
  final int? httpStatus;
  final String? termsVersion;
  final String? privacyVersion;

  const QuickAuthException(
    this.code,
    this.httpStatus, {
    this.termsVersion,
    this.privacyVersion,
  });
}

/// Testbares Interface für die Kommunikation mit den Quick-Auth-Endpunkten des Backends.
abstract class QuickAuthApi {
  Future<BackendSetupInfo> fetchSetupInfo(
    String serverUrl, {
    required String locale,
  });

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
  });
}

/// Schlanker HTTP-Client auf Basis von `dart:io` ohne zusätzliche Paketabhängigkeiten.
class HttpQuickAuthClient implements QuickAuthApi {
  final Duration timeout;

  const HttpQuickAuthClient({this.timeout = const Duration(seconds: 15)});

  static Uri buildApiUri(
    String serverUrl,
    String route, {
    Map<String, String> query = const <String, String>{},
  }) {
    final trimmed = serverUrl.trim().replaceAll(RegExp(r'/+$'), '');
    final base = trimmed.endsWith('/index.php') ? trimmed : '$trimmed/index.php';
    final uri = Uri.parse(base);
    return uri.replace(
      queryParameters: <String, String>{
        'route': route,
        ...query,
      },
    );
  }

  @override
  Future<BackendSetupInfo> fetchSetupInfo(
    String serverUrl, {
    required String locale,
  }) async {
    final uri = buildApiUri(
      serverUrl,
      'api/v1/app/setup-info',
      query: <String, String>{'lang': locale},
    );
    final client = HttpClient()..connectionTimeout = timeout;
    try {
      final request = await client.getUrl(uri).timeout(timeout);
      request.headers.set(HttpHeaders.acceptHeader, 'application/json');
      final response = await request.close().timeout(timeout);
      final body = await utf8.decodeStream(response).timeout(timeout);
      final decoded = _tryDecodeJson(body);
      if (response.statusCode != 200 || decoded == null || decoded['success'] != true) {
        final error = decoded?['error'];
        throw QuickAuthException(
          error is String && error.isNotEmpty ? error : 'server_error',
          response.statusCode,
        );
      }
      return BackendSetupInfo.fromJson(decoded);
    } on QuickAuthException {
      rethrow;
    } on TimeoutException {
      throw const QuickAuthException('network_error', null);
    } on SocketException {
      throw const QuickAuthException('network_error', null);
    } on HttpException {
      throw const QuickAuthException('network_error', null);
    } on HandshakeException {
      throw const QuickAuthException('network_error', null);
    } finally {
      client.close(force: true);
    }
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
    final uri = buildApiUri(serverUrl, 'api/v1/app/quick-auth');
    final client = HttpClient()..connectionTimeout = timeout;
    try {
      final request = await client.postUrl(uri).timeout(timeout);
      request.headers.contentType = ContentType.json;
      request.headers.set(HttpHeaders.acceptHeader, 'application/json');
      final payload = jsonEncode(<String, dynamic>{
        'email': email,
        'password': password,
        'accepted_legal': acceptedLegal,
        'terms_version': termsVersion,
        'privacy_version': privacyVersion,
        'locale': locale,
        'device_token': deviceToken,
        'device_name': deviceName,
      });
      request.write(payload);
      final response = await request.close().timeout(timeout);
      final body = await utf8.decodeStream(response).timeout(timeout);
      final decoded = _tryDecodeJson(body);
      if ((response.statusCode != 200 && response.statusCode != 201) ||
          decoded == null ||
          decoded['success'] != true) {
        final error = decoded?['error'];
        throw QuickAuthException(
          error is String && error.isNotEmpty ? error : 'server_error',
          response.statusCode,
          termsVersion: decoded?['terms_version'] as String?,
          privacyVersion: decoded?['privacy_version'] as String?,
        );
      }
      return QuickAuthResult.fromJson(decoded);
    } on QuickAuthException {
      rethrow;
    } on TimeoutException {
      throw const QuickAuthException('network_error', null);
    } on SocketException {
      throw const QuickAuthException('network_error', null);
    } on HttpException {
      throw const QuickAuthException('network_error', null);
    } on HandshakeException {
      throw const QuickAuthException('network_error', null);
    } finally {
      client.close(force: true);
    }
  }

  Map<String, dynamic>? _tryDecodeJson(String body) {
    try {
      final decoded = jsonDecode(body);
      return decoded is Map<String, dynamic> ? decoded : null;
    } catch (_) {
      return null;
    }
  }
}
