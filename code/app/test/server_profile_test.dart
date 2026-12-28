import 'package:flutter_test/flutter_test.dart';
import 'package:trackingplatform/core/models/server_profile.dart';

void main() {
  group('ServerProfile URL & Parameter-Validierung', () {
    test('normalisiert gültige http/https URLs inkl. Unterpfad', () {
      expect(
        ServerProfile.normalizeServerUrl(
          ' HTTPS://nearbyyou.justweird.one/tracking-test/ ',
        ),
        'https://nearbyyou.justweird.one/tracking-test',
      );
      expect(
        ServerProfile.normalizeServerUrl('http://localhost:8080///'),
        'http://localhost:8080',
      );
    });

    test('lehnt ungültige URLs mit Query, Fragment, Userinfo oder Fremd-Schema ab', () {
      expect(ServerProfile.normalizeServerUrl(''), isNull);
      expect(ServerProfile.normalizeServerUrl('ftp://example.org'), isNull);
      expect(
        ServerProfile.normalizeServerUrl('https://user:pass@example.org'),
        isNull,
      );
      expect(
        ServerProfile.normalizeServerUrl('https://example.org/?foo=1'),
        isNull,
      );
      expect(
        ServerProfile.normalizeServerUrl('https://example.org/#frag'),
        isNull,
      );
    });

    test('begrenzt Tracking-Parameter auf erlaubte Grenzen und prüft Token-Format', () {
      final profile = ServerProfile(
        id: 'p1',
        serverUrl: 'https://example.org/app/',
        intervalSeconds: 0,
        uploadIntervalSeconds: 999999,
        maxAccuracyMeters: 5,
        warmupSeconds: 99,
        autoStartOnBoot: false,
      );

      expect(profile.serverUrl, 'https://example.org/app');
      expect(
        profile.positionsEndpointUrl,
        'https://example.org/app/index.php?route=api/v1/positions',
      );
      expect(profile.isInsecureHttp, isFalse);
      expect(profile.intervalSeconds, ServerProfile.minIntervalSeconds);
      expect(
        profile.uploadIntervalSeconds,
        ServerProfile.maxUploadIntervalSeconds,
      );
      expect(profile.maxAccuracyMeters, ServerProfile.minAccuracyMetersLimit);
      expect(profile.warmupSeconds, ServerProfile.maxWarmupSeconds);

      final httpProfile = ServerProfile(
        id: 'p2',
        serverUrl: 'http://localhost:8080/tracking',
        intervalSeconds: 5000,
        uploadIntervalSeconds: 0,
      );
      expect(httpProfile.isInsecureHttp, isTrue);
      expect(httpProfile.intervalSeconds, ServerProfile.maxIntervalSeconds);
      expect(
        httpProfile.uploadIntervalSeconds,
        ServerProfile.minUploadIntervalSeconds,
      );

      final roundTrip = ServerProfile.fromJson(profile.toJson());
      expect(roundTrip, profile);

      final channelMap = httpProfile.toChannelMap('dvt_test');
      expect(channelMap['profileName'], '');
      expect(channelMap.containsKey('uploadIntervalSeconds'), isTrue);
      expect(channelMap.containsKey('minDistanceMeters'), isFalse);

      expect(ServerProfile.hasDeviceTokenPrefix(' dvt_123 '), isTrue);
      expect(ServerProfile.hasDeviceTokenPrefix('abc_123'), isFalse);
      expect(
        ServerProfile.isValidTokenFormat(
          'dvt_ABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789abcdefg',
        ),
        isTrue,
      );
      expect(ServerProfile.isValidTokenFormat('dvt_short'), isFalse);

      final gen1 = ServerProfile.generateDeviceToken();
      final gen2 = ServerProfile.generateDeviceToken();
      expect(gen1.length, 47);
      expect(ServerProfile.isValidTokenFormat(gen1), isTrue);
      expect(ServerProfile.isValidTokenFormat(gen2), isTrue);
      expect(gen1, isNot(gen2));
    });

    test('verwendet 2 Sekunden als Standard-Erfassungsintervall', () {
      expect(ServerProfile.defaultIntervalSeconds, 2);
      final created = ServerProfile(id: 'd1', serverUrl: 'https://example.org');
      expect(created.intervalSeconds, 2);
      final restored = ServerProfile.fromJson(<String, dynamic>{
        'id': 'd2',
        'serverUrl': 'https://example.org',
      });
      expect(restored.intervalSeconds, 2);
    });
  });
}
