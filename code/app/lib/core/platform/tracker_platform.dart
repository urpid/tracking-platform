import 'dart:async';

import 'package:flutter/foundation.dart';
import 'package:flutter/services.dart';

import '../models/permissions_status.dart';
import '../models/server_profile.dart';
import '../models/tracker_status.dart';

/// Plattformunabhängige Schnittstelle zum nativen Hintergrund-Tracking-Dienst.
/// Auf Android über Kotlin-Foreground-Service umgesetzt, später unter iOS über Swift/CLLocationManager.
abstract class TrackerPlatformApi {
  Stream<TrackerStatus> get statusStream;

  Future<TrackerStatus> startTracking(
    ServerProfile profile,
    String deviceToken,
  );
  Future<TrackerStatus> stopTracking();
  Future<TrackerStatus> flushNow();
  Future<TrackerStatus> getStatus();
  Future<TrackerStatus> updateConfig(ServerProfile profile, String deviceToken);
  Future<void> setAppLanguage(String languageKey);
  Future<PermissionsStatus> getPermissionsStatus();
  Future<PermissionsStatus> requestForegroundLocationPermission();
  Future<PermissionsStatus> requestBackgroundLocationPermission();
  Future<PermissionsStatus> requestNotificationPermission();
  Future<PermissionsStatus> requestBatteryOptimizationExemption();
  Future<void> openAppSettings();
  Future<bool> setWebViewCookies(String url, List<String> cookieHeaders);
}

class MethodChannelTrackerPlatform implements TrackerPlatformApi {
  static const MethodChannel _methodChannel = MethodChannel(
    'justweird.trackingplatform/tracker',
  );
  static const EventChannel _eventChannel = EventChannel(
    'justweird.trackingplatform/tracker_events',
  );

  Stream<TrackerStatus>? _cachedStream;

  @override
  Stream<TrackerStatus> get statusStream {
    if (kIsWeb || defaultTargetPlatform != TargetPlatform.android) {
      return const Stream<TrackerStatus>.empty();
    }
    return _cachedStream ??= _eventChannel
        .receiveBroadcastStream()
        .where((event) => event is Map)
        .map((event) => TrackerStatus.fromMap(event as Map<dynamic, dynamic>))
        .asBroadcastStream();
  }

  @override
  Future<TrackerStatus> startTracking(
    ServerProfile profile,
    String deviceToken,
  ) async {
    final result = await _methodChannel.invokeMapMethod<dynamic, dynamic>(
      'startTracking',
      profile.toChannelMap(deviceToken),
    );
    return result != null
        ? TrackerStatus.fromMap(result)
        : const TrackerStatus.empty();
  }

  @override
  Future<TrackerStatus> stopTracking() async {
    final result = await _methodChannel.invokeMapMethod<dynamic, dynamic>(
      'stopTracking',
    );
    return result != null
        ? TrackerStatus.fromMap(result)
        : const TrackerStatus.empty();
  }

  @override
  Future<TrackerStatus> flushNow() async {
    final result = await _methodChannel.invokeMapMethod<dynamic, dynamic>(
      'flushNow',
    );
    return result != null
        ? TrackerStatus.fromMap(result)
        : const TrackerStatus.empty();
  }

  @override
  Future<TrackerStatus> getStatus() async {
    try {
      final result = await _methodChannel.invokeMapMethod<dynamic, dynamic>(
        'getStatus',
      );
      return result != null
          ? TrackerStatus.fromMap(result)
          : const TrackerStatus.empty();
    } on MissingPluginException {
      return const TrackerStatus.empty();
    }
  }

  @override
  Future<TrackerStatus> updateConfig(
    ServerProfile profile,
    String deviceToken,
  ) async {
    try {
      final result = await _methodChannel.invokeMapMethod<dynamic, dynamic>(
        'updateConfig',
        profile.toChannelMap(deviceToken),
      );
      return result != null
          ? TrackerStatus.fromMap(result)
          : const TrackerStatus.empty();
    } on MissingPluginException {
      return const TrackerStatus.empty();
    }
  }

  @override
  Future<void> setAppLanguage(String languageKey) async {
    try {
      await _methodChannel.invokeMethod<void>(
        'setAppLanguage',
        <String, dynamic>{'language': languageKey},
      );
    } on MissingPluginException {
      // Auf Nicht-Android-Hosts still ignorieren
    }
  }

  @override
  Future<PermissionsStatus> getPermissionsStatus() async {
    try {
      final result = await _methodChannel.invokeMapMethod<dynamic, dynamic>(
        'getPermissionsStatus',
      );
      return result != null
          ? PermissionsStatus.fromMap(result)
          : const PermissionsStatus.unknown();
    } on MissingPluginException {
      return const PermissionsStatus.unknown();
    }
  }

  @override
  Future<PermissionsStatus> requestForegroundLocationPermission() async {
    final result = await _methodChannel.invokeMapMethod<dynamic, dynamic>(
      'requestForegroundLocationPermission',
    );
    return result != null
        ? PermissionsStatus.fromMap(result)
        : const PermissionsStatus.unknown();
  }

  @override
  Future<PermissionsStatus> requestBackgroundLocationPermission() async {
    final result = await _methodChannel.invokeMapMethod<dynamic, dynamic>(
      'requestBackgroundLocationPermission',
    );
    return result != null
        ? PermissionsStatus.fromMap(result)
        : const PermissionsStatus.unknown();
  }

  @override
  Future<PermissionsStatus> requestNotificationPermission() async {
    final result = await _methodChannel.invokeMapMethod<dynamic, dynamic>(
      'requestNotificationPermission',
    );
    return result != null
        ? PermissionsStatus.fromMap(result)
        : const PermissionsStatus.unknown();
  }

  @override
  Future<PermissionsStatus> requestBatteryOptimizationExemption() async {
    final result = await _methodChannel.invokeMapMethod<dynamic, dynamic>(
      'requestBatteryOptimizationExemption',
    );
    return result != null
        ? PermissionsStatus.fromMap(result)
        : const PermissionsStatus.unknown();
  }

  @override
  Future<void> openAppSettings() async {
    await _methodChannel.invokeMethod<void>('openAppSettings');
  }

  @override
  Future<bool> setWebViewCookies(
    String url,
    List<String> cookieHeaders,
  ) async {
    if (kIsWeb || defaultTargetPlatform != TargetPlatform.android) {
      return false;
    }
    try {
      final ok = await _methodChannel.invokeMethod<bool>(
        'setWebViewCookies',
        <String, dynamic>{'url': url, 'cookies': cookieHeaders},
      );
      return ok == true;
    } on MissingPluginException {
      return false;
    }
  }
}
