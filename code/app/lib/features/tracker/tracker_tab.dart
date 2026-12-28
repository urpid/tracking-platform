import 'package:flutter/material.dart';

import '../../core/i18n/app_strings.dart';
import '../../core/models/tracker_status.dart';
import '../../core/state/app_state.dart';

/// Tab „GPS-Tracker“: Ein/Aus-Steuerung, Live-Status, Offline-Queue und Upload-Flush.
class TrackerTab extends StatelessWidget {
  final AppState state;
  final VoidCallback onOpenProfilesTab;

  const TrackerTab({
    super.key,
    required this.state,
    required this.onOpenProfilesTab,
  });

  @override
  Widget build(BuildContext context) {
    final s = AppStringsScope.of(context);
    return ListenableBuilder(
      listenable: state,
      builder: (context, _) {
        final profile = state.activeProfile;
        final status = state.trackerStatus;
        final perms = state.permissions;
        final hasToken = state.activeProfileHasToken;

        return RefreshIndicator(
          onRefresh: state.refreshNativeState,
          child: ListView(
            padding: const EdgeInsets.all(16),
            children: <Widget>[
              if (state.uiError != null)
                _AlertCard(
                  icon: Icons.error_outline,
                  color: Theme.of(context).colorScheme.errorContainer,
                  foreground: Theme.of(context).colorScheme.onErrorContainer,
                  title: s.noticeTitle,
                  message: s.translateUiError(state.uiError!),
                  actionLabel: s.dismissButton,
                  onAction: state.clearError,
                ),
              if (status.isPausedAfterBoot)
                _AlertCard(
                  icon: Icons.restart_alt,
                  color: Theme.of(context).colorScheme.tertiaryContainer,
                  foreground: Theme.of(context).colorScheme.onTertiaryContainer,
                  title: s.bootPausedTitle,
                  message: s.bootPausedMessage,
                  actionLabel: s.resumeNowButton,
                  onAction: state.isBusy ? null : state.startTracking,
                ),
              if (profile == null || !hasToken)
                _AlertCard(
                  icon: Icons.key_off_outlined,
                  color: Theme.of(context).colorScheme.secondaryContainer,
                  foreground: Theme.of(
                    context,
                  ).colorScheme.onSecondaryContainer,
                  title: profile == null
                      ? s.trackerNoServerTitle
                      : s.trackerMissingTokenTitle,
                  message: profile == null
                      ? s.trackerNoServerMessage
                      : s.missingTokenMessage,
                  actionLabel: s.goToSettingsButton,
                  onAction: onOpenProfilesTab,
                ),
              if (!perms.isReadyForBackgroundTracking)
                _AlertCard(
                  icon: Icons.location_disabled_outlined,
                  color: Theme.of(context).colorScheme.surfaceContainerHighest,
                  foreground: Theme.of(context).colorScheme.onSurface,
                  title: s.checkBackgroundPermissionsTitle,
                  message: s.permissionHint(
                    perms.fineLocation,
                    perms.backgroundLocation,
                    perms.notifications,
                  ),
                  actionLabel: s.checkButton,
                  onAction: onOpenProfilesTab,
                ),
              _ControlCard(
                profileUrl: profile?.serverUrl ?? '—',
                status: status,
                canStart: profile != null && hasToken && !state.isBusy,
                onToggle: (enable) {
                  if (enable) {
                    state.startTracking();
                  } else {
                    state.stopTracking();
                  }
                },
              ),
              const SizedBox(height: 12),
              _MetricsGrid(status: status),
              const SizedBox(height: 12),
              _QueueAndUploadCard(
                status: status,
                isBusy: state.isBusy,
                onFlushNow: profile != null && hasToken && !state.isBusy
                    ? state.flushNow
                    : null,
              ),
            ],
          ),
        );
      },
    );
  }
}

class _ControlCard extends StatelessWidget {
  final String profileUrl;
  final TrackerStatus status;
  final bool canStart;
  final ValueChanged<bool> onToggle;

  const _ControlCard({
    required this.profileUrl,
    required this.status,
    required this.canStart,
    required this.onToggle,
  });

  @override
  Widget build(BuildContext context) {
    final s = AppStringsScope.of(context);
    final scheme = Theme.of(context).colorScheme;
    final activeColor = status.isRunning
        ? scheme.primaryContainer
        : scheme.surfaceContainerLow;

    final canToggle = status.isRunning || canStart;

    return Card(
      color: activeColor,
      clipBehavior: Clip.antiAlias,
      child: InkWell(
        key: const Key('tracker_control_card'),
        onTap: canToggle ? () => onToggle(!status.isRunning) : null,
        child: Padding(
          padding: const EdgeInsets.all(16),
          child: Row(
            children: <Widget>[
              Icon(
                status.isRunning ? Icons.gps_fixed : Icons.gps_not_fixed,
                size: 32,
                color: status.isRunning ? scheme.primary : scheme.outline,
              ),
              const SizedBox(width: 14),
              Expanded(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: <Widget>[
                    Text(
                      status.isRunning
                          ? s.trackingActiveTitle(status.motionState)
                          : s.trackingStoppedTitle,
                      style: Theme.of(context).textTheme.titleMedium?.copyWith(
                        fontWeight: FontWeight.w600,
                      ),
                    ),
                    const SizedBox(height: 2),
                    Text(
                      profileUrl,
                      style: Theme.of(context).textTheme.bodySmall,
                      overflow: TextOverflow.ellipsis,
                    ),
                  ],
                ),
              ),
              Switch(
                key: const Key('tracker_main_switch'),
                value: status.isRunning,
                onChanged: canToggle ? onToggle : null,
              ),
            ],
          ),
        ),
      ),
    );
  }
}

class _MetricsGrid extends StatelessWidget {
  final TrackerStatus status;

  const _MetricsGrid({required this.status});

  @override
  Widget build(BuildContext context) {
    final s = AppStringsScope.of(context);
    final tiles = <_MetricData>[
      _MetricData(
        icon: Icons.schedule,
        label: s.metricLastFix,
        value: _formatClockTime(status.lastFixTimeMs),
      ),
      _MetricData(
        icon: Icons.my_location,
        label: s.metricAccuracy,
        value: status.lastAccuracyMeters != null
            ? '± ${status.lastAccuracyMeters!.toStringAsFixed(1)} m'
            : '—',
      ),
      _MetricData(
        icon: Icons.speed,
        label: s.metricSpeed,
        value: status.lastSpeedMps != null
            ? '${(status.lastSpeedMps! * 3.6).toStringAsFixed(1)} km/h'
            : '—',
      ),
      _MetricData(
        icon: Icons.battery_charging_full,
        label: s.metricBattery,
        value: status.batteryVoltage != null
            ? '${status.batteryVoltage!.toStringAsFixed(2)} V'
            : '—',
      ),
      _MetricData(
        icon: Icons.signal_cellular_alt,
        label: s.metricSignal,
        value: status.signalDbm != null ? '${status.signalDbm} dBm' : '—',
      ),
      _MetricData(
        icon: Icons.satellite_alt,
        label: s.metricSource,
        value: switch (status.locationProvider) {
          'fused' => 'Fused GNSS',
          'gps' => s.sourceGpsFallback,
          _ => '—',
        },
      ),
      _MetricData(
        icon: Icons.filter_alt_outlined,
        label: s.metricFixes,
        value: '${status.acceptedCount} / ${status.filteredCount}',
      ),
      _MetricData(
        icon: Icons.tune,
        label: s.metricOperationMode,
        value: switch (status.operationMode) {
          'heartbeat' => s.modeHeartbeat,
          'debug' => s.modeDebug,
          'debug_awake' => s.modeDebugAwake,
          _ => s.modeOff,
        },
      ),
      _MetricData(
        icon: Icons.directions_run,
        label: s.metricMotionState,
        value: !status.isRunning
            ? '—'
            : (status.motionState == 'stationary'
                  ? s.motionStationary
                  : s.motionMoving),
      ),
    ];

    return GridView.builder(
      shrinkWrap: true,
      physics: const NeverScrollableScrollPhysics(),
      itemCount: tiles.length,
      gridDelegate: const SliverGridDelegateWithFixedCrossAxisCount(
        crossAxisCount: 2,
        crossAxisSpacing: 8,
        mainAxisSpacing: 8,
        childAspectRatio: 2.1,
      ),
      itemBuilder: (context, index) {
        final item = tiles[index];
        return Card(
          margin: EdgeInsets.zero,
          child: Padding(
            padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 10),
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              mainAxisAlignment: MainAxisAlignment.center,
              children: <Widget>[
                Row(
                  children: <Widget>[
                    Icon(
                      item.icon,
                      size: 16,
                      color: Theme.of(context).colorScheme.primary,
                    ),
                    const SizedBox(width: 6),
                    Expanded(
                      child: Text(
                        item.label,
                        style: Theme.of(context).textTheme.bodySmall,
                        overflow: TextOverflow.ellipsis,
                      ),
                    ),
                  ],
                ),
                const SizedBox(height: 4),
                Text(
                  item.value,
                  style: Theme.of(
                    context,
                  ).textTheme.titleSmall?.copyWith(fontWeight: FontWeight.w600),
                  overflow: TextOverflow.ellipsis,
                ),
              ],
            ),
          ),
        );
      },
    );
  }
}

class _QueueAndUploadCard extends StatelessWidget {
  final TrackerStatus status;
  final bool isBusy;
  final VoidCallback? onFlushNow;

  const _QueueAndUploadCard({
    required this.status,
    required this.isBusy,
    required this.onFlushNow,
  });

  @override
  Widget build(BuildContext context) {
    final s = AppStringsScope.of(context);
    final errorText = s.translateUploadError(status.lastUploadError);
    return Card(
      child: Padding(
        padding: const EdgeInsets.all(16),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: <Widget>[
            Row(
              children: <Widget>[
                Icon(
                  Icons.cloud_upload_outlined,
                  color: Theme.of(context).colorScheme.primary,
                ),
                const SizedBox(width: 8),
                Text(
                  s.queueCardTitle,
                  style: Theme.of(context).textTheme.titleMedium,
                ),
              ],
            ),
            const SizedBox(height: 12),
            _KeyValueRow(
              label: s.queuedLabel,
              value: s.positionsCount(status.queuedCount),
            ),
            const SizedBox(height: 6),
            _KeyValueRow(
              label: s.lastSuccessLabel,
              value: _formatClockTime(status.lastUploadSuccessMs),
            ),
            const SizedBox(height: 6),
            _KeyValueRow(
              label: s.lastHttpStatusLabel,
              value: status.lastUploadHttpStatus?.toString() ?? '—',
            ),
            if (errorText != null) ...<Widget>[
              const SizedBox(height: 8),
              Text(
                errorText,
                style: TextStyle(
                  color: Theme.of(context).colorScheme.error,
                  fontWeight: FontWeight.w500,
                ),
              ),
            ],
            const SizedBox(height: 14),
            SizedBox(
              width: double.infinity,
              child: FilledButton.tonalIcon(
                key: const Key('tracker_flush_button'),
                onPressed: onFlushNow,
                icon: isBusy
                    ? const SizedBox(
                        width: 16,
                        height: 16,
                        child: CircularProgressIndicator(strokeWidth: 2),
                      )
                    : const Icon(Icons.send),
                label: Text(s.sendNowButton),
              ),
            ),
          ],
        ),
      ),
    );
  }
}

class _KeyValueRow extends StatelessWidget {
  final String label;
  final String value;

  const _KeyValueRow({required this.label, required this.value});

  @override
  Widget build(BuildContext context) {
    return Row(
      mainAxisAlignment: MainAxisAlignment.spaceBetween,
      children: <Widget>[
        Text(label, style: Theme.of(context).textTheme.bodyMedium),
        Text(
          value,
          style: Theme.of(
            context,
          ).textTheme.bodyMedium?.copyWith(fontWeight: FontWeight.w600),
        ),
      ],
    );
  }
}

class _AlertCard extends StatelessWidget {
  final IconData icon;
  final Color color;
  final Color foreground;
  final String title;
  final String message;
  final String? actionLabel;
  final VoidCallback? onAction;

  const _AlertCard({
    required this.icon,
    required this.color,
    required this.foreground,
    required this.title,
    required this.message,
    this.actionLabel,
    this.onAction,
  });

  @override
  Widget build(BuildContext context) {
    return Card(
      color: color,
      margin: const EdgeInsets.only(bottom: 12),
      child: Padding(
        padding: const EdgeInsets.all(14),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: <Widget>[
            Row(
              children: <Widget>[
                Icon(icon, color: foreground, size: 20),
                const SizedBox(width: 8),
                Expanded(
                  child: Text(
                    title,
                    style: Theme.of(context).textTheme.titleSmall?.copyWith(
                      color: foreground,
                      fontWeight: FontWeight.w600,
                    ),
                  ),
                ),
              ],
            ),
            const SizedBox(height: 6),
            Text(message, style: TextStyle(color: foreground)),
            if (actionLabel != null) ...<Widget>[
              const SizedBox(height: 8),
              Align(
                alignment: Alignment.centerRight,
                child: TextButton(
                  onPressed: onAction,
                  child: Text(actionLabel!, style: TextStyle(color: foreground)),
                ),
              ),
            ],
          ],
        ),
      ),
    );
  }
}

class _MetricData {
  final IconData icon;
  final String label;
  final String value;

  const _MetricData({
    required this.icon,
    required this.label,
    required this.value,
  });
}

String _formatClockTime(int? epochMs) {
  if (epochMs == null || epochMs <= 0) return '—';
  final dt = DateTime.fromMillisecondsSinceEpoch(epochMs).toLocal();
  String two(int n) => n.toString().padLeft(2, '0');
  return '${two(dt.hour)}:${two(dt.minute)}:${two(dt.second)}';
}
