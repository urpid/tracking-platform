import 'dart:convert';

import 'package:flutter_secure_storage/flutter_secure_storage.dart';
import 'package:shared_preferences/shared_preferences.dart';

import '../i18n/app_strings.dart';
import '../models/server_profile.dart';

/// Abstraktion für die sichere Ablage von Device-Tokens (Android Keystore / iOS Keychain).
abstract class SecureTokenStore {
  Future<String?> read(String key);
  Future<void> write(String key, String value);
  Future<void> delete(String key);
}

class FlutterSecureTokenStore implements SecureTokenStore {
  final FlutterSecureStorage _storage;

  FlutterSecureTokenStore({FlutterSecureStorage? storage})
    : _storage =
          storage ??
          const FlutterSecureStorage(
            aOptions: AndroidOptions(),
            iOptions: IOSOptions(
              accessibility: KeychainAccessibility.first_unlock,
            ),
          );

  @override
  Future<String?> read(String key) => _storage.read(key: key);

  @override
  Future<void> write(String key, String value) =>
      _storage.write(key: key, value: value);

  @override
  Future<void> delete(String key) => _storage.delete(key: key);
}

/// Verwaltet Server-Profile (Preferences) und zugehörige Device-Tokens (Keystore).
class ProfileRepository {
  static const String _profilesKey = 'tp_profiles_v1';
  static const String _activeProfileIdKey = 'tp_active_profile_id_v1';
  static const String _tokenKeyPrefix = 'tp_profile_token_';
  static const String _languageKey = 'tp_app_language_v1';

  final SharedPreferences _prefs;
  final SecureTokenStore _tokenStore;

  ProfileRepository({
    required SharedPreferences preferences,
    SecureTokenStore? tokenStore,
  }) : _prefs = preferences,
       _tokenStore = tokenStore ?? FlutterSecureTokenStore();

  List<ServerProfile> loadProfiles() {
    final raw = _prefs.getString(_profilesKey);
    if (raw == null || raw.trim().isEmpty) {
      return const <ServerProfile>[];
    }
    try {
      final decoded = jsonDecode(raw);
      if (decoded is! List) {
        return const <ServerProfile>[];
      }
      final result = <ServerProfile>[];
      for (final item in decoded) {
        if (item is Map<String, dynamic>) {
          final profile = ServerProfile.fromJson(item);
          if (profile.id.isNotEmpty &&
              ServerProfile.normalizeServerUrl(profile.serverUrl) != null) {
            result.add(profile);
          }
        } else if (item is Map) {
          final profile = ServerProfile.fromJson(
            Map<String, dynamic>.from(item),
          );
          if (profile.id.isNotEmpty &&
              ServerProfile.normalizeServerUrl(profile.serverUrl) != null) {
            result.add(profile);
          }
        }
      }
      if (result.length > 1) {
        final activeId = _prefs.getString(_activeProfileIdKey);
        final kept = result.cast<ServerProfile?>().firstWhere(
          (p) => p?.id == activeId,
          orElse: () => result.first,
        )!;
        return List<ServerProfile>.unmodifiable(<ServerProfile>[kept]);
      }
      return List<ServerProfile>.unmodifiable(result);
    } catch (_) {
      return const <ServerProfile>[];
    }
  }

  String? getActiveProfileId() {
    final activeId = _prefs.getString(_activeProfileIdKey);
    if (activeId == null || activeId.trim().isEmpty) {
      return null;
    }
    final profiles = loadProfiles();
    final exists = profiles.any((p) => p.id == activeId);
    if (exists) {
      return activeId;
    }
    return profiles.isNotEmpty ? profiles.first.id : null;
  }

  Future<void> setActiveProfileId(String? profileId) async {
    if (profileId == null || profileId.trim().isEmpty) {
      await _prefs.remove(_activeProfileIdKey);
      return;
    }
    await _prefs.setString(_activeProfileIdKey, profileId);
  }

  Future<List<ServerProfile>> saveProfile(
    ServerProfile profile, {
    String? newToken,
    bool clearToken = false,
  }) async {
    final existing = loadProfiles();
    for (final old in existing) {
      if (old.id != profile.id) {
        await _tokenStore.delete(_tokenKey(old.id));
      }
    }
    final single = <ServerProfile>[profile];
    await _persistProfiles(single);
    await setActiveProfileId(profile.id);

    if (clearToken) {
      await _tokenStore.delete(_tokenKey(profile.id));
    } else if (newToken != null && newToken.trim().isNotEmpty) {
      await _tokenStore.write(_tokenKey(profile.id), newToken.trim());
    }

    return List<ServerProfile>.unmodifiable(single);
  }

  Future<List<ServerProfile>> deleteProfile(String profileId) async {
    final profiles = loadProfiles()
        .where((p) => p.id != profileId)
        .toList(growable: false);
    await _persistProfiles(profiles);
    await _tokenStore.delete(_tokenKey(profileId));

    final activeId = _prefs.getString(_activeProfileIdKey);
    if (activeId == profileId) {
      await setActiveProfileId(profiles.isNotEmpty ? profiles.first.id : null);
    }
    return List<ServerProfile>.unmodifiable(profiles);
  }

  Future<String?> getToken(String profileId) async {
    final raw = await _tokenStore.read(_tokenKey(profileId));
    if (raw == null) return null;
    final trimmed = raw.trim();
    return trimmed.isEmpty ? null : trimmed;
  }

  Future<bool> hasToken(String profileId) async {
    final token = await getToken(profileId);
    return token != null && token.isNotEmpty;
  }

  Future<Set<String>> loadProfileIdsWithTokens(
    Iterable<ServerProfile> profiles,
  ) async {
    final ids = <String>{};
    for (final profile in profiles) {
      if (await hasToken(profile.id)) {
        ids.add(profile.id);
      }
    }
    return ids;
  }

  AppLanguage loadAppLanguage() {
    return AppLanguage.fromStorageKey(_prefs.getString(_languageKey));
  }

  Future<void> setAppLanguage(AppLanguage language) async {
    await _prefs.setString(_languageKey, language.storageKey);
  }

  Future<void> _persistProfiles(List<ServerProfile> profiles) async {
    final encoded = jsonEncode(
      profiles.map((p) => p.toJson()).toList(growable: false),
    );
    await _prefs.setString(_profilesKey, encoded);
  }

  String _tokenKey(String profileId) => '$_tokenKeyPrefix$profileId';
}
