import 'dart:async';

import 'package:flutter/foundation.dart';
import 'package:flutter/services.dart';

import '../i18n/app_strings.dart';
import '../models/permissions_status.dart';
import '../models/server_profile.dart';
import '../models/tracker_status.dart';
import '../platform/tracker_platform.dart';
import '../storage/profile_repository.dart';

/// Zentraler Zustand der App für Profile, native Tracking-Steuerung und Berechtigungen.
class AppState extends ChangeNotifier {
  final ProfileRepository _repository;
  final TrackerPlatformApi _platform;

  List<ServerProfile> _profiles = const <ServerProfile>[];
  String? _activeProfileId;
  Set<String> _profilesWithTokens = const <String>{};
  AppLanguage _appLanguage = AppLanguage.system;
  TrackerStatus _trackerStatus = const TrackerStatus.empty();
  PermissionsStatus _permissions = const PermissionsStatus.unknown();
  bool _isInitialized = false;
  bool _isBusy = false;
  String? _uiError;

  StreamSubscription<TrackerStatus>? _statusSubscription;

  AppState({
    required ProfileRepository repository,
    required TrackerPlatformApi platform,
  }) : _repository = repository,
       _platform = platform;

  List<ServerProfile> get profiles => _profiles;
  String? get activeProfileId => _activeProfileId;
  Set<String> get profilesWithTokens => _profilesWithTokens;
  AppLanguage get appLanguage => _appLanguage;
  TrackerStatus get trackerStatus => _trackerStatus;
  PermissionsStatus get permissions => _permissions;
  bool get isInitialized => _isInitialized;
  bool get isBusy => _isBusy;
  String? get uiError => _uiError;

  ServerProfile? get activeProfile {
    if (_profiles.isEmpty) return null;
    for (final p in _profiles) {
      if (p.id == _activeProfileId) return p;
    }
    return _profiles.first;
  }

  bool hasTokenForProfile(String profileId) =>
      _profilesWithTokens.contains(profileId);

  bool get activeProfileHasToken {
    final active = activeProfile;
    return active != null && hasTokenForProfile(active.id);
  }

  Future<void> initialize() async {
    _profiles = _repository.loadProfiles();
    _activeProfileId = _repository.getActiveProfileId();
    _appLanguage = _repository.loadAppLanguage();
    await _syncAppLanguageToNative(_appLanguage);
    _profilesWithTokens = await _repository.loadProfileIdsWithTokens(
      _profiles,
    );

    _statusSubscription?.cancel();
    _statusSubscription = _platform.statusStream.listen((status) {
      _trackerStatus = status;
      notifyListeners();
    });

    await refreshNativeState();
    _isInitialized = true;
    notifyListeners();
  }

  Future<void> refreshNativeState() async {
    try {
      final results = await Future.wait<dynamic>(<Future<dynamic>>[
        _platform.getStatus(),
        _platform.getPermissionsStatus(),
      ]);
      _trackerStatus = results[0] as TrackerStatus;
      _permissions = results[1] as PermissionsStatus;
      notifyListeners();
    } catch (_) {
      // Auf Nicht-Android-Desktop/Test-Hosts still ignorieren
    }
  }

  void clearError() {
    if (_uiError != null) {
      _uiError = null;
      notifyListeners();
    }
  }

  Future<void> setAppLanguage(AppLanguage language) async {
    await _repository.setAppLanguage(language);
    if (_appLanguage != language) {
      _appLanguage = language;
      notifyListeners();
    }
    await _syncAppLanguageToNative(language);
  }

  Future<void> _syncAppLanguageToNative(AppLanguage language) async {
    try {
      await _platform.setAppLanguage(language.storageKey);
    } catch (_) {
      // Native Notification-Synchronisation darf Sprachwechsel nicht blockieren
    }
  }

  Future<void> selectProfile(String profileId) async {
    await _repository.setActiveProfileId(profileId);
    _activeProfileId = profileId;
    _uiError = null;
    notifyListeners();

    final selected = activeProfile;
    if (selected != null) {
      final token = await _repository.getToken(selected.id);
      if (token != null && token.isNotEmpty) {
        await _syncConfigToNative(selected, token);
      }
    }
  }

  Future<void> saveProfile(
    ServerProfile profile, {
    String? newToken,
    bool clearToken = false,
  }) async {
    _setBusy(true);
    try {
      _profiles = await _repository.saveProfile(
        profile,
        newToken: newToken,
        clearToken: clearToken,
      );
      _activeProfileId = _repository.getActiveProfileId();
      _profilesWithTokens = await _repository.loadProfileIdsWithTokens(
        _profiles,
      );

      if (profile.id == _activeProfileId) {
        final effectiveToken = await _repository.getToken(profile.id);
        if (effectiveToken != null && effectiveToken.isNotEmpty) {
          await _syncConfigToNative(profile, effectiveToken);
        }
      }
      _uiError = null;
    } finally {
      _setBusy(false);
    }
  }

  Future<void> deleteProfile(String profileId) async {
    _setBusy(true);
    try {
      if (_trackerStatus.isRunning &&
          _trackerStatus.activeProfileId == profileId) {
        await stopTracking();
      }
      _profiles = await _repository.deleteProfile(profileId);
      _activeProfileId = _repository.getActiveProfileId();
      _profilesWithTokens = await _repository.loadProfileIdsWithTokens(
        _profiles,
      );
      _uiError = null;
    } finally {
      _setBusy(false);
    }
  }

  Future<String?> getToken(String profileId) => _repository.getToken(profileId);

  Future<void> startTracking() async {
    final profile = activeProfile;
    if (profile == null) {
      _uiError = 'ui_error:no_server';
      notifyListeners();
      return;
    }
    final token = await _repository.getToken(profile.id);
    if (token == null || token.isEmpty) {
      _uiError = 'ui_error:missing_token';
      notifyListeners();
      return;
    }

    _setBusy(true);
    try {
      _permissions = await _platform.getPermissionsStatus();
      if (!_permissions.fineLocation) {
        _permissions = await _platform.requestForegroundLocationPermission();
      }
      if (!_permissions.fineLocation) {
        _uiError = 'ui_error:missing_fine_location';
        return;
      }
      if (!_permissions.notifications) {
        _permissions = await _platform.requestNotificationPermission();
      }
      _trackerStatus = await _platform.startTracking(profile, token);
      _uiError = null;
    } on PlatformException catch (e) {
      _uiError = e.message ?? 'ui_error:start_failed';
    } catch (_) {
      _uiError = 'ui_error:start_failed';
    } finally {
      _setBusy(false);
    }
  }

  Future<void> stopTracking() async {
    _setBusy(true);
    try {
      _trackerStatus = await _platform.stopTracking();
      _uiError = null;
    } on PlatformException catch (e) {
      _uiError = e.message ?? 'ui_error:stop_failed';
    } finally {
      _setBusy(false);
    }
  }

  Future<void> flushNow() async {
    _setBusy(true);
    try {
      final profile = activeProfile;
      if (profile != null && !_trackerStatus.isRunning) {
        final token = await _repository.getToken(profile.id);
        if (token != null && token.isNotEmpty) {
          await _syncConfigToNative(profile, token);
        }
      }
      _trackerStatus = await _platform.flushNow();
      _uiError = null;
    } on PlatformException catch (e) {
      _uiError = e.message ?? 'ui_error:flush_failed';
    } finally {
      _setBusy(false);
    }
  }

  Future<void> refreshPermissions() async {
    try {
      _permissions = await _platform.getPermissionsStatus();
      notifyListeners();
    } catch (_) {}
  }

  Future<void> requestForegroundPermission() async {
    try {
      _permissions = await _platform.requestForegroundLocationPermission();
      _uiError = null;
    } on PlatformException catch (e) {
      _uiError = e.message;
    }
    notifyListeners();
  }

  Future<void> requestBackgroundPermission() async {
    try {
      _permissions = await _platform.requestBackgroundLocationPermission();
      _uiError = null;
    } on PlatformException catch (e) {
      _uiError = e.message;
    }
    notifyListeners();
  }

  Future<void> requestNotificationPermission() async {
    try {
      _permissions = await _platform.requestNotificationPermission();
      _uiError = null;
    } on PlatformException catch (e) {
      _uiError = e.message;
    }
    notifyListeners();
  }

  Future<void> requestBatteryOptimizationExemption() async {
    try {
      _permissions = await _platform.requestBatteryOptimizationExemption();
      _uiError = null;
    } on PlatformException catch (e) {
      _uiError = e.message;
    }
    notifyListeners();
  }

  Future<void> openAppSettings() async {
    await _platform.openAppSettings();
  }

  Future<bool> setWebViewCookies(String url, List<String> cookieHeaders) {
    return _platform.setWebViewCookies(url, cookieHeaders);
  }

  Future<void> _syncConfigToNative(ServerProfile profile, String token) async {
    try {
      _trackerStatus = await _platform.updateConfig(profile, token);
    } catch (_) {}
  }

  void _setBusy(bool busy) {
    _isBusy = busy;
    notifyListeners();
  }

  @override
  void dispose() {
    _statusSubscription?.cancel();
    super.dispose();
  }
}
