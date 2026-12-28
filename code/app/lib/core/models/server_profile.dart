import 'dart:convert';
import 'dart:math' as math;

/// Konfiguration für ein Backend-Server-Profil inkl. Tracking-Parametern.
class ServerProfile {
  static const String hostedPlatformUrl = 'https://tp.justweird.one';

  static const int minIntervalSeconds = 1;
  static const int maxIntervalSeconds = 3600;
  static const int defaultIntervalSeconds = 2;

  static const int minUploadIntervalSeconds = 1;
  static const int maxUploadIntervalSeconds = 86400;
  static const int defaultUploadIntervalSeconds = 30;

  static const int minAccuracyMetersLimit = 15;
  static const int maxAccuracyMetersLimit = 100;
  static const int defaultAccuracyMeters = 40;

  static const int minWarmupSeconds = 0;
  static const int maxWarmupSeconds = 30;
  static const int defaultWarmupSeconds = 10;

  static final RegExp _tokenRegex = RegExp(r'^dvt_[A-Za-z0-9_-]{43}$');

  final String id;
  final String serverUrl;
  final int intervalSeconds;
  final int uploadIntervalSeconds;
  final int maxAccuracyMeters;
  final int warmupSeconds;
  final bool autoStartOnBoot;

  ServerProfile({
    required this.id,
    required String serverUrl,
    int intervalSeconds = defaultIntervalSeconds,
    int uploadIntervalSeconds = defaultUploadIntervalSeconds,
    int maxAccuracyMeters = defaultAccuracyMeters,
    int warmupSeconds = defaultWarmupSeconds,
    this.autoStartOnBoot = true,
  }) : serverUrl = normalizeServerUrl(serverUrl) ?? serverUrl.trim(),
       intervalSeconds = clampInt(
         intervalSeconds,
         minIntervalSeconds,
         maxIntervalSeconds,
       ),
       uploadIntervalSeconds = clampInt(
         uploadIntervalSeconds,
         minUploadIntervalSeconds,
         maxUploadIntervalSeconds,
       ),
       maxAccuracyMeters = clampInt(
         maxAccuracyMeters,
         minAccuracyMetersLimit,
         maxAccuracyMetersLimit,
       ),
       warmupSeconds = clampInt(
         warmupSeconds,
         minWarmupSeconds,
         maxWarmupSeconds,
       );

  static int clampInt(int value, int minVal, int maxVal) {
    return math.max(minVal, math.min(maxVal, value));
  }

  /// Normalisiert und validiert eine Server-URL (http/https ohne Query/Fragment/Userinfo).
  static String? normalizeServerUrl(String raw) {
    final trimmed = raw.trim();
    if (trimmed.isEmpty) {
      return null;
    }
    final uri = Uri.tryParse(trimmed);
    if (uri == null || !uri.hasScheme) {
      return null;
    }
    final scheme = uri.scheme.toLowerCase();
    if (scheme != 'http' && scheme != 'https') {
      return null;
    }
    if (uri.host.trim().isEmpty || uri.userInfo.isNotEmpty) {
      return null;
    }
    if (uri.hasQuery || uri.hasFragment) {
      return null;
    }
    var path = uri.path.replaceAll(RegExp(r'/+$'), '');
    if (path == '/') {
      path = '';
    }
    final normalized = uri.replace(scheme: scheme, path: path).toString();
    return normalized.endsWith('/')
        ? normalized.substring(0, normalized.length - 1)
        : normalized;
  }

  static bool hasDeviceTokenPrefix(String raw) {
    return raw.trim().startsWith('dvt_');
  }

  static bool isValidTokenFormat(String raw) {
    return _tokenRegex.hasMatch(raw.trim());
  }

  /// Erzeugt ein kryptographisch zufälliges `dvt_`-Device-Token (kompatibel zu `TokenService.php`).
  static String generateDeviceToken() {
    final random = math.Random.secure();
    final bytes = List<int>.generate(32, (_) => random.nextInt(256));
    final encoded = base64UrlEncode(bytes).replaceAll('=', '');
    return 'dvt_$encoded';
  }

  bool get isInsecureHttp {
    final uri = Uri.tryParse(serverUrl);
    return uri != null && uri.scheme.toLowerCase() == 'http';
  }

  String get positionsEndpointUrl => serverUrl.endsWith('/index.php')
      ? '$serverUrl?route=api/v1/positions'
      : '$serverUrl/index.php?route=api/v1/positions';

  ServerProfile copyWith({
    String? id,
    String? serverUrl,
    int? intervalSeconds,
    int? uploadIntervalSeconds,
    int? maxAccuracyMeters,
    int? warmupSeconds,
    bool? autoStartOnBoot,
  }) {
    return ServerProfile(
      id: id ?? this.id,
      serverUrl: serverUrl ?? this.serverUrl,
      intervalSeconds: intervalSeconds ?? this.intervalSeconds,
      uploadIntervalSeconds:
          uploadIntervalSeconds ?? this.uploadIntervalSeconds,
      maxAccuracyMeters: maxAccuracyMeters ?? this.maxAccuracyMeters,
      warmupSeconds: warmupSeconds ?? this.warmupSeconds,
      autoStartOnBoot: autoStartOnBoot ?? this.autoStartOnBoot,
    );
  }

  Map<String, dynamic> toJson() {
    return <String, dynamic>{
      'id': id,
      'serverUrl': serverUrl,
      'intervalSeconds': intervalSeconds,
      'uploadIntervalSeconds': uploadIntervalSeconds,
      'maxAccuracyMeters': maxAccuracyMeters,
      'warmupSeconds': warmupSeconds,
      'autoStartOnBoot': autoStartOnBoot,
    };
  }

  Map<String, dynamic> toChannelMap(String deviceToken) {
    return <String, dynamic>{
      'profileId': id,
      'profileName': '',
      'serverUrl': serverUrl,
      'deviceToken': deviceToken.trim(),
      'intervalSeconds': intervalSeconds,
      'uploadIntervalSeconds': uploadIntervalSeconds,
      'maxAccuracyMeters': maxAccuracyMeters,
      'warmupSeconds': warmupSeconds,
      'autoStartOnBoot': autoStartOnBoot,
    };
  }

  factory ServerProfile.fromJson(Map<String, dynamic> json) {
    return ServerProfile(
      id: (json['id'] as String?) ?? '',
      serverUrl: (json['serverUrl'] as String?) ?? '',
      intervalSeconds:
          (json['intervalSeconds'] as num?)?.toInt() ?? defaultIntervalSeconds,
      uploadIntervalSeconds:
          (json['uploadIntervalSeconds'] as num?)?.toInt() ??
          defaultUploadIntervalSeconds,
      maxAccuracyMeters:
          (json['maxAccuracyMeters'] as num?)?.toInt() ?? defaultAccuracyMeters,
      warmupSeconds:
          (json['warmupSeconds'] as num?)?.toInt() ?? defaultWarmupSeconds,
      autoStartOnBoot: (json['autoStartOnBoot'] as bool?) ?? true,
    );
  }

  @override
  bool operator ==(Object other) {
    if (identical(this, other)) return true;
    return other is ServerProfile &&
        other.id == id &&
        other.serverUrl == serverUrl &&
        other.intervalSeconds == intervalSeconds &&
        other.uploadIntervalSeconds == uploadIntervalSeconds &&
        other.maxAccuracyMeters == maxAccuracyMeters &&
        other.warmupSeconds == warmupSeconds &&
        other.autoStartOnBoot == autoStartOnBoot;
  }

  @override
  int get hashCode => Object.hash(
    id,
    serverUrl,
    intervalSeconds,
    uploadIntervalSeconds,
    maxAccuracyMeters,
    warmupSeconds,
    autoStartOnBoot,
  );
}
