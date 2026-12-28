import 'package:flutter/material.dart';
import 'package:shared_preferences/shared_preferences.dart';

import 'app.dart';
import 'core/legal/app_legal_notices.dart';
import 'core/platform/tracker_platform.dart';
import 'core/state/app_state.dart';
import 'core/storage/profile_repository.dart';

Future<void> main() async {
  WidgetsFlutterBinding.ensureInitialized();
  registerAppNativeLicenses();
  final prefs = await SharedPreferences.getInstance();
  final repository = ProfileRepository(preferences: prefs);
  final appState = AppState(
    repository: repository,
    platform: MethodChannelTrackerPlatform(),
  );
  await appState.initialize();

  runApp(TrackingPlatformApp(appState: appState));
}
