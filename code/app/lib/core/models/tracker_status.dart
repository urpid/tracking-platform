/// Aktueller Laufzeitstatus des nativen GPS-Tracking-Dienstes.
class TrackerStatus {
  final bool isRunning;
  final bool isPausedAfterBoot;
  final String? activeProfileId;
  final String? activeProfileName;
  final int? lastFixTimeMs;
  final double? lastAccuracyMeters;
  final double? lastSpeedMps;
  final double? batteryVoltage;
  final int? signalDbm;
  final int queuedCount;
  final int acceptedCount;
  final int filteredCount;
  final int? lastUploadSuccessMs;
  final int? lastUploadHttpStatus;
  final String? lastUploadError;
  final String? locationProvider;
  final int? nextRetryAtMs;
  final String? motionState;
  final String operationMode;
  final String? operationModeRevision;
  final String? lastCommandType;
  final String? lastCommandStatus;

  const TrackerStatus({
    required this.isRunning,
    required this.isPausedAfterBoot,
    required this.activeProfileId,
    required this.activeProfileName,
    required this.lastFixTimeMs,
    required this.lastAccuracyMeters,
    required this.lastSpeedMps,
    required this.batteryVoltage,
    this.signalDbm,
    required this.queuedCount,
    required this.acceptedCount,
    required this.filteredCount,
    required this.lastUploadSuccessMs,
    required this.lastUploadHttpStatus,
    required this.lastUploadError,
    required this.locationProvider,
    required this.nextRetryAtMs,
    this.motionState,
    this.operationMode = 'off',
    this.operationModeRevision,
    this.lastCommandType,
    this.lastCommandStatus,
  });

  const TrackerStatus.empty()
    : isRunning = false,
      isPausedAfterBoot = false,
      activeProfileId = null,
      activeProfileName = null,
      lastFixTimeMs = null,
      lastAccuracyMeters = null,
      lastSpeedMps = null,
      batteryVoltage = null,
      signalDbm = null,
      queuedCount = 0,
      acceptedCount = 0,
      filteredCount = 0,
      lastUploadSuccessMs = null,
      lastUploadHttpStatus = null,
      lastUploadError = null,
      locationProvider = null,
      nextRetryAtMs = null,
      motionState = null,
      operationMode = 'off',
      operationModeRevision = null,
      lastCommandType = null,
      lastCommandStatus = null;

  factory TrackerStatus.fromMap(Map<dynamic, dynamic> map) {
    return TrackerStatus(
      isRunning: map['isRunning'] == true,
      isPausedAfterBoot: map['isPausedAfterBoot'] == true,
      activeProfileId: _nonEmptyString(map['activeProfileId']),
      activeProfileName: _nonEmptyString(map['activeProfileName']),
      lastFixTimeMs: _asInt(map['lastFixTimeMs']),
      lastAccuracyMeters: _asDouble(map['lastAccuracyMeters']),
      lastSpeedMps: _asDouble(map['lastSpeedMps']),
      batteryVoltage: _asDouble(map['batteryVoltage']),
      signalDbm: _asInt(map['signalDbm']),
      queuedCount: _asInt(map['queuedCount']) ?? 0,
      acceptedCount: _asInt(map['acceptedCount']) ?? 0,
      filteredCount: _asInt(map['filteredCount']) ?? 0,
      lastUploadSuccessMs: _asInt(map['lastUploadSuccessMs']),
      lastUploadHttpStatus: _asInt(map['lastUploadHttpStatus']),
      lastUploadError: _nonEmptyString(map['lastUploadError']),
      locationProvider: _nonEmptyString(map['locationProvider']),
      nextRetryAtMs: _asInt(map['nextRetryAtMs']),
      motionState: _nonEmptyString(map['motionState']),
      operationMode: _nonEmptyString(map['operationMode']) ?? 'off',
      operationModeRevision: _nonEmptyString(map['operationModeRevision']),
      lastCommandType: _nonEmptyString(map['lastCommandType']),
      lastCommandStatus: _nonEmptyString(map['lastCommandStatus']),
    );
  }

  static String? _nonEmptyString(dynamic value) {
    if (value is! String) return null;
    final trimmed = value.trim();
    return trimmed.isEmpty ? null : trimmed;
  }

  static int? _asInt(dynamic value) {
    if (value is int) return value;
    if (value is num) return value.toInt();
    return null;
  }

  static double? _asDouble(dynamic value) {
    if (value is double) return value.isFinite ? value : null;
    if (value is num) {
      final d = value.toDouble();
      return d.isFinite ? d : null;
    }
    return null;
  }

  TrackerStatus copyWith({
    bool? isRunning,
    bool? isPausedAfterBoot,
    String? activeProfileId,
    String? activeProfileName,
    int? lastFixTimeMs,
    double? lastAccuracyMeters,
    double? lastSpeedMps,
    double? batteryVoltage,
    int? signalDbm,
    int? queuedCount,
    int? acceptedCount,
    int? filteredCount,
    int? lastUploadSuccessMs,
    int? lastUploadHttpStatus,
    String? lastUploadError,
    String? locationProvider,
    int? nextRetryAtMs,
    String? motionState,
    String? operationMode,
    String? operationModeRevision,
    String? lastCommandType,
    String? lastCommandStatus,
  }) {
    return TrackerStatus(
      isRunning: isRunning ?? this.isRunning,
      isPausedAfterBoot: isPausedAfterBoot ?? this.isPausedAfterBoot,
      activeProfileId: activeProfileId ?? this.activeProfileId,
      activeProfileName: activeProfileName ?? this.activeProfileName,
      lastFixTimeMs: lastFixTimeMs ?? this.lastFixTimeMs,
      lastAccuracyMeters: lastAccuracyMeters ?? this.lastAccuracyMeters,
      lastSpeedMps: lastSpeedMps ?? this.lastSpeedMps,
      batteryVoltage: batteryVoltage ?? this.batteryVoltage,
      signalDbm: signalDbm ?? this.signalDbm,
      queuedCount: queuedCount ?? this.queuedCount,
      acceptedCount: acceptedCount ?? this.acceptedCount,
      filteredCount: filteredCount ?? this.filteredCount,
      lastUploadSuccessMs: lastUploadSuccessMs ?? this.lastUploadSuccessMs,
      lastUploadHttpStatus: lastUploadHttpStatus ?? this.lastUploadHttpStatus,
      lastUploadError: lastUploadError ?? this.lastUploadError,
      locationProvider: locationProvider ?? this.locationProvider,
      nextRetryAtMs: nextRetryAtMs ?? this.nextRetryAtMs,
      motionState: motionState ?? this.motionState,
      operationMode: operationMode ?? this.operationMode,
      operationModeRevision:
          operationModeRevision ?? this.operationModeRevision,
      lastCommandType: lastCommandType ?? this.lastCommandType,
      lastCommandStatus: lastCommandStatus ?? this.lastCommandStatus,
    );
  }
}
