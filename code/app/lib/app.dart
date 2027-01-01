import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:flutter_localizations/flutter_localizations.dart';

import 'core/i18n/app_strings.dart';
import 'core/models/server_profile.dart';
import 'core/network/quick_auth_client.dart';
import 'core/state/app_state.dart';
import 'features/backend/backend_tab.dart';
import 'features/landing/landing_page.dart';
import 'features/landing/quick_auth_page.dart';
import 'features/profiles/profiles_tab.dart';
import 'features/tracker/tracker_tab.dart';

class TrackingPlatformApp extends StatefulWidget {
  final AppState appState;
  final BackendWebViewBuilder? webViewBuilder;
  final QuickAuthApi? quickAuthApi;
  final QuickAuthLegalUrlOpener? onOpenLegalUrl;
  final QuickAuthCookieApplier? onApplySessionCookies;
  final ValueChanged<String>? onQuickAuthTokenGenerated;
  final VoidCallback? onPendingSessionCheckTriggered;

  const TrackingPlatformApp({
    super.key,
    required this.appState,
    this.webViewBuilder,
    this.quickAuthApi,
    this.onOpenLegalUrl,
    this.onApplySessionCookies,
    this.onQuickAuthTokenGenerated,
    this.onPendingSessionCheckTriggered,
  });

  @override
  State<TrackingPlatformApp> createState() => _TrackingPlatformAppState();
}

class _TrackingPlatformAppState extends State<TrackingPlatformApp>
    with WidgetsBindingObserver {
  final GlobalKey<NavigatorState> _navigatorKey = GlobalKey<NavigatorState>();
  final GlobalKey<BackendTabState> _backendTabKey = GlobalKey<BackendTabState>();
  final GlobalKey<ProfilesTabState> _profilesTabKey =
      GlobalKey<ProfilesTabState>();
  int _selectedIndex = 0;
  bool _landingInitialized = false;
  bool _showLandingPage = false;
  bool _landingOpenedFromSettings = false;
  bool _awaitingQuickAuthVerification = false;

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addObserver(this);
  }

  @override
  void dispose() {
    WidgetsBinding.instance.removeObserver(this);
    super.dispose();
  }

  @override
  void didChangeAppLifecycleState(AppLifecycleState state) {
    if (state == AppLifecycleState.resumed) {
      widget.appState.refreshNativeState();
      if (_awaitingQuickAuthVerification) {
        _backendTabKey.currentState?.checkPendingVerificationSession();
      }
    }
  }

  @override
  void didChangeLocales(List<Locale>? locales) {
    if (mounted) {
      setState(() {});
    }
  }

  void _openQuickAuthFromLanding() {
    final navigator = _navigatorKey.currentState;
    if (navigator == null) return;
    final initialUrl =
        widget.appState.activeProfile?.serverUrl ??
        ServerProfile.hostedPlatformUrl;
    navigator.push(
      MaterialPageRoute<void>(
        builder: (_) => QuickAuthPage(
          appState: widget.appState,
          api: widget.quickAuthApi ?? const HttpQuickAuthClient(),
          initialServerUrl: initialUrl,
          onOpenLegalUrl: widget.onOpenLegalUrl,
          onApplySessionCookies: widget.onApplySessionCookies,
          onTokenGenerated: widget.onQuickAuthTokenGenerated,
          onCompleted: (result) {
            if (!mounted) return;
            setState(() {
              _awaitingQuickAuthVerification =
                  result.status == 'pending_verification';
              _showLandingPage = false;
              _landingOpenedFromSettings = false;
              _selectedIndex = 0;
            });
          },
        ),
      ),
    );
  }

  void _startSetupFromLanding({
    String? prefilledServerUrl,
    bool autoGenerateToken = false,
  }) {
    setState(() {
      _awaitingQuickAuthVerification = false;
      _showLandingPage = false;
      _landingOpenedFromSettings = false;
      _selectedIndex = 2;
    });
    WidgetsBinding.instance.addPostFrameCallback((_) {
      if (!mounted) return;
      _profilesTabKey.currentState?.openProfileEditor(
        initialServerUrl: prefilledServerUrl,
        autoGenerateToken: autoGenerateToken,
      );
    });
  }

  void _openLandingFromSettings() {
    setState(() {
      _showLandingPage = true;
      _landingOpenedFromSettings = true;
    });
  }

  void _closeLanding() {
    setState(() {
      final returnToSettings = _landingOpenedFromSettings;
      _showLandingPage = false;
      _landingOpenedFromSettings = false;
      if (returnToSettings) {
        _selectedIndex = 2;
      }
    });
  }

  @override
  Widget build(BuildContext context) {
    const seed = Color(0xFF0F766E);
    return ListenableBuilder(
      listenable: widget.appState,
      builder: (context, _) {
        if (widget.appState.isInitialized && !_landingInitialized) {
          _landingInitialized = true;
          _showLandingPage = widget.appState.activeProfile == null;
        }
        if (widget.appState.activeProfile == null &&
            _awaitingQuickAuthVerification) {
          _awaitingQuickAuthVerification = false;
        }
        final strings = AppStrings.resolveLocales(
          widget.appState.appLanguage,
          WidgetsBinding.instance.platformDispatcher.locales,
        );
        return AppStringsScope(
          strings: strings,
          child: MaterialApp(
            navigatorKey: _navigatorKey,
            title: 'JustWeird Tracking Platform',
            locale: Locale(strings.isGerman ? 'de' : 'en'),
            supportedLocales: const <Locale>[Locale('de'), Locale('en')],
            localizationsDelegates: GlobalMaterialLocalizations.delegates,
            debugShowCheckedModeBanner: false,
            theme: ThemeData(
              useMaterial3: true,
              colorScheme: ColorScheme.fromSeed(
                seedColor: seed,
                brightness: Brightness.light,
              ),
            ),
            darkTheme: ThemeData(
              useMaterial3: true,
              colorScheme: ColorScheme.fromSeed(
                seedColor: seed,
                brightness: Brightness.dark,
              ),
            ),
            home: !widget.appState.isInitialized
                ? const Scaffold(
                    body: Center(child: CircularProgressIndicator()),
                  )
                : _showLandingPage
                ? PopScope(
                    canPop: false,
                    onPopInvokedWithResult: (didPop, _) async {
                      if (didPop) return;
                      if (_landingOpenedFromSettings) {
                        _closeLanding();
                      } else {
                        await SystemNavigator.pop();
                      }
                    },
                    child: LandingPage(
                      state: widget.appState,
                      showBackButton: _landingOpenedFromSettings,
                      onBack: _landingOpenedFromSettings ? _closeLanding : null,
                      onStartQuickAuth: _openQuickAuthFromLanding,
                      onStartCustomSetup: () =>
                          _startSetupFromLanding(autoGenerateToken: true),
                      onStartHostedSetup: () => _startSetupFromLanding(
                        prefilledServerUrl: ServerProfile.hostedPlatformUrl,
                        autoGenerateToken: true,
                      ),
                      onClose: _closeLanding,
                    ),
                  )
                : PopScope(
                    canPop: false,
                    onPopInvokedWithResult: (didPop, _) async {
                      if (didPop) return;
                      if (_selectedIndex == 0) {
                        final handled =
                            await (_backendTabKey.currentState
                                    ?.handleSystemBack() ??
                                Future<bool>.value(false));
                        if (handled) return;
                        await SystemNavigator.pop();
                      } else {
                        setState(() => _selectedIndex = 0);
                      }
                    },
                    child: Scaffold(
                      appBar: AppBar(
                        title: const Text('Tracking Platform'),
                        actions: <Widget>[
                          Padding(
                            padding: const EdgeInsets.only(right: 12),
                            child: Chip(
                              avatar: Icon(
                                widget.appState.trackerStatus.isRunning
                                    ? Icons.gps_fixed
                                    : Icons.gps_off,
                                size: 16,
                              ),
                              label: Text(
                                widget.appState.trackerStatus.isRunning
                                    ? strings.gpsActiveChip
                                    : strings.gpsOffChip,
                              ),
                            ),
                          ),
                        ],
                      ),
                      body: IndexedStack(
                        index: _selectedIndex,
                        children: <Widget>[
                          BackendTab(
                            key: _backendTabKey,
                            state: widget.appState,
                            onOpenProfilesTab: () =>
                                setState(() => _selectedIndex = 2),
                            webViewBuilder: widget.webViewBuilder,
                            onPendingVerificationResolved: () {
                              if (_awaitingQuickAuthVerification && mounted) {
                                setState(
                                  () => _awaitingQuickAuthVerification = false,
                                );
                              }
                            },
                            onPendingSessionCheckTriggered:
                                widget.onPendingSessionCheckTriggered,
                          ),
                          TrackerTab(
                            state: widget.appState,
                            onOpenProfilesTab: () =>
                                setState(() => _selectedIndex = 2),
                          ),
                          ProfilesTab(
                            key: _profilesTabKey,
                            state: widget.appState,
                            onOpenLandingPage: _openLandingFromSettings,
                          ),
                        ],
                      ),
                      bottomNavigationBar: NavigationBar(
                        selectedIndex: _selectedIndex,
                        onDestinationSelected: (index) =>
                            setState(() => _selectedIndex = index),
                        destinations: <NavigationDestination>[
                          NavigationDestination(
                            icon: const Icon(Icons.public_outlined),
                            selectedIcon: const Icon(Icons.public),
                            label: strings.navBackend,
                          ),
                          NavigationDestination(
                            icon: const Icon(Icons.my_location_outlined),
                            selectedIcon: const Icon(Icons.my_location),
                            label: strings.navTracker,
                          ),
                          NavigationDestination(
                            icon: const Icon(Icons.tune_outlined),
                            selectedIcon: const Icon(Icons.tune),
                            label: strings.navSettings,
                          ),
                        ],
                      ),
                    ),
                  ),
          ),
        );
      },
    );
  }
}
