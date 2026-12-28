/// Übersicht aller für das Hintergrund-Tracking relevanten Android-Berechtigungen.
class PermissionsStatus {
  final bool fineLocation;
  final bool coarseLocation;
  final bool backgroundLocation;
  final bool notifications;
  final bool batteryOptimizationIgnored;
  final int androidSdkInt;

  const PermissionsStatus({
    required this.fineLocation,
    required this.coarseLocation,
    required this.backgroundLocation,
    required this.notifications,
    required this.batteryOptimizationIgnored,
    required this.androidSdkInt,
  });

  const PermissionsStatus.unknown()
    : fineLocation = false,
      coarseLocation = false,
      backgroundLocation = false,
      notifications = false,
      batteryOptimizationIgnored = false,
      androidSdkInt = 0;

  factory PermissionsStatus.fromMap(Map<dynamic, dynamic> map) {
    return PermissionsStatus(
      fineLocation: map['fineLocation'] == true,
      coarseLocation: map['coarseLocation'] == true,
      backgroundLocation: map['backgroundLocation'] == true,
      notifications: map['notifications'] == true,
      batteryOptimizationIgnored: map['batteryOptimizationIgnored'] == true,
      androidSdkInt: (map['androidSdkInt'] as num?)?.toInt() ?? 0,
    );
  }

  bool get hasForegroundLocation => fineLocation || coarseLocation;

  bool get isReadyForForegroundTracking => fineLocation && notifications;

  bool get isReadyForBackgroundTracking =>
      fineLocation && backgroundLocation && notifications;
}
