import 'package:flutter_test/flutter_test.dart';
import 'package:shared_preferences/shared_preferences.dart';
import 'package:trackingplatform/core/i18n/app_strings.dart';
import 'package:trackingplatform/core/models/server_profile.dart';
import 'package:trackingplatform/core/storage/profile_repository.dart';

class _InMemoryTokenStore implements SecureTokenStore {
  final Map<String, String> _values = <String, String>{};

  @override
  Future<void> delete(String key) async => _values.remove(key);

  @override
  Future<String?> read(String key) async => _values[key];

  @override
  Future<void> write(String key, String value) async => _values[key] = value;

  Map<String, String> dumpForAssert() => Map<String, String>.unmodifiable(_values);
}

void main() {
  test('speichert Profile in SharedPreferences und Tokens getrennt im SecureTokenStore', () async {
    SharedPreferences.setMockInitialValues(<String, Object>{});
    final prefs = await SharedPreferences.getInstance();
    final secureStore = _InMemoryTokenStore();
    final repo = ProfileRepository(
      preferences: prefs,
      tokenStore: secureStore,
    );

    final p1 = ServerProfile(
      id: 'p1',
      serverUrl: 'https://nearbyyou.justweird.one/tracking-test/',
    );
    final p2 = ServerProfile(
      id: 'p2',
      serverUrl: 'https://track.example.org',
    );

    await repo.saveProfile(p1, newToken: 'dvt_token_one');
    expect(repo.loadProfiles().length, 1);
    expect(repo.getActiveProfileId(), 'p1');
    expect(await repo.getToken('p1'), 'dvt_token_one');

    // Speichern eines neuen Profils ersetzt das bisherige Einzel-Profil und räumt das alte Token auf
    await repo.saveProfile(p2, newToken: 'dvt_token_two');

    final loaded = repo.loadProfiles();
    expect(loaded.length, 1);
    expect(loaded.single.id, 'p2');
    expect(repo.getActiveProfileId(), 'p2');
    expect(await repo.getToken('p1'), isNull);
    expect(await repo.getToken('p2'), 'dvt_token_two');

    // Sicherstellen, dass kein Token im SharedPreferences-JSON liegt
    final rawPrefs = prefs.getString('tp_profiles_v1') ?? '';
    expect(rawPrefs.contains('dvt_token_one'), isFalse);
    expect(rawPrefs.contains('dvt_token_two'), isFalse);

    // Löschen entfernt Profil samt Token und leert aktive Profil-ID
    await repo.deleteProfile('p2');
    expect(repo.loadProfiles(), isEmpty);
    expect(await repo.getToken('p2'), isNull);
    expect(secureStore.dumpForAssert().containsKey('tp_profile_token_p2'), isFalse);
    expect(repo.getActiveProfileId(), isNull);
  });

  test('speichert gewählte App-Sprache in SharedPreferences', () async {
    SharedPreferences.setMockInitialValues(<String, Object>{});
    final prefs = await SharedPreferences.getInstance();
    final repo = ProfileRepository(
      preferences: prefs,
      tokenStore: _InMemoryTokenStore(),
    );

    expect(repo.loadAppLanguage(), AppLanguage.system);
    await repo.setAppLanguage(AppLanguage.en);
    expect(repo.loadAppLanguage(), AppLanguage.en);
    await repo.setAppLanguage(AppLanguage.de);
    expect(repo.loadAppLanguage(), AppLanguage.de);
  });
}
