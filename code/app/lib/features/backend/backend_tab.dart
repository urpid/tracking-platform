import 'package:flutter/material.dart';
import 'package:webview_flutter/webview_flutter.dart';

import '../../core/i18n/app_strings.dart';
import '../../core/models/server_profile.dart';
import '../../core/state/app_state.dart';

typedef BackendWebViewBuilder =
    Widget Function(BuildContext context, ServerProfile profile);

/// Tab „Backend“: Eingebettete WebView mit dauerhaften Cookies & Profilwechsel.
class BackendTab extends StatefulWidget {
  final AppState state;
  final VoidCallback onOpenProfilesTab;
  final BackendWebViewBuilder? webViewBuilder;

  const BackendTab({
    super.key,
    required this.state,
    required this.onOpenProfilesTab,
    this.webViewBuilder,
  });

  @override
  State<BackendTab> createState() => BackendTabState();
}

class BackendTabState extends State<BackendTab> {
  WebViewController? _controller;
  String? _loadedProfileId;
  String? _loadedUrl;
  int _progress = 0;
  String? _loadError;

  @override
  void initState() {
    super.initState();
    _syncWebViewProfile();
  }

  @override
  void didUpdateWidget(covariant BackendTab oldWidget) {
    super.didUpdateWidget(oldWidget);
    _syncWebViewProfile();
  }

  void _syncWebViewProfile() {
    if (widget.webViewBuilder != null) return;
    final profile = widget.state.activeProfile;
    if (profile == null) {
      _loadedProfileId = null;
      _loadedUrl = null;
      return;
    }
    if (_controller == null) {
      final controller = WebViewController()
        ..setJavaScriptMode(JavaScriptMode.unrestricted)
        ..setNavigationDelegate(
          NavigationDelegate(
            onProgress: (progress) {
              if (!mounted) return;
              setState(() => _progress = progress);
            },
            onPageStarted: (_) {
              if (!mounted) return;
              setState(() => _loadError = null);
            },
            onWebResourceError: (error) {
              if (error.isForMainFrame == false) return;
              if (!mounted) return;
              setState(() {
                _loadError = error.description.trim();
              });
            },
          ),
        );
      _controller = controller;
    }

    if (_loadedProfileId != profile.id || _loadedUrl != profile.serverUrl) {
      _loadedProfileId = profile.id;
      _loadedUrl = profile.serverUrl;
      _loadError = null;
      final uri = Uri.tryParse(profile.serverUrl);
      if (uri != null) {
        _controller?.loadRequest(uri);
      }
    }
  }

  Future<bool> handleSystemBack() async {
    final ctrl = _controller;
    if (ctrl != null && await ctrl.canGoBack()) {
      await ctrl.goBack();
      return true;
    }
    return false;
  }

  Future<void> _goBack() async {
    await handleSystemBack();
  }

  Future<void> _goForward() async {
    final ctrl = _controller;
    if (ctrl != null && await ctrl.canGoForward()) {
      await ctrl.goForward();
    }
  }

  Future<void> reloadIfOnLoginPage() async {
    final ctrl = _controller;
    if (ctrl == null) return;
    try {
      final current = await ctrl.currentUrl();
      if (current == null || current.isEmpty) return;
      final lower = current.toLowerCase();
      if (lower.contains('anmelden') || lower.contains('login')) {
        await ctrl.reload();
      }
    } catch (_) {
      // Ignorieren, falls die WebView noch nicht bereit ist.
    }
  }

  Future<void> _reload() async {
    final hadError = _loadError != null;
    setState(() => _loadError = null);
    final ctrl = _controller;
    if (ctrl == null) return;
    if (hadError && _loadedUrl != null) {
      final uri = Uri.tryParse(_loadedUrl!);
      if (uri != null) {
        await ctrl.loadRequest(uri);
        return;
      }
    }
    await ctrl.reload();
  }

  @override
  Widget build(BuildContext context) {
    final s = AppStringsScope.of(context);
    return ListenableBuilder(
      listenable: widget.state,
      builder: (context, _) {
        _syncWebViewProfile();
        final profile = widget.state.activeProfile;
        if (profile == null) {
          return _EmptyProfilesView(
            onCreateProfile: widget.onOpenProfilesTab,
          );
        }

        return Column(
          children: <Widget>[
            _BackendToolbar(
              onBack: widget.webViewBuilder == null ? _goBack : null,
              onForward: widget.webViewBuilder == null ? _goForward : null,
              onReload: widget.webViewBuilder == null ? _reload : null,
            ),
            if (profile.isInsecureHttp)
              Material(
                color: Theme.of(context).colorScheme.errorContainer,
                child: Padding(
                  padding: const EdgeInsets.symmetric(
                    horizontal: 12,
                    vertical: 6,
                  ),
                  child: Row(
                    children: <Widget>[
                      Icon(
                        Icons.warning_amber_rounded,
                        size: 18,
                        color: Theme.of(context).colorScheme.onErrorContainer,
                      ),
                      const SizedBox(width: 8),
                      Expanded(
                        child: Text(
                          s.insecureHttpWarning,
                          style: TextStyle(
                            fontSize: 12,
                            color: Theme.of(
                              context,
                            ).colorScheme.onErrorContainer,
                          ),
                        ),
                      ),
                    ],
                  ),
                ),
              ),
            if (widget.webViewBuilder == null &&
                _progress > 0 &&
                _progress < 100)
              LinearProgressIndicator(value: _progress / 100.0, minHeight: 2),
            Expanded(
              child: widget.webViewBuilder != null
                  ? widget.webViewBuilder!(context, profile)
                  : _buildPlatformWebView(context, profile),
            ),
          ],
        );
      },
    );
  }

  Widget _buildPlatformWebView(BuildContext context, ServerProfile profile) {
    final s = AppStringsScope.of(context);
    if (_loadError != null) {
      final errorMessage = _loadError!.isEmpty ? s.pageLoadFailed : _loadError!;
      return Center(
        child: Padding(
          padding: const EdgeInsets.all(24),
          child: Column(
            mainAxisSize: MainAxisSize.min,
            children: <Widget>[
              Icon(
                Icons.cloud_off_rounded,
                size: 56,
                color: Theme.of(context).colorScheme.outline,
              ),
              const SizedBox(height: 16),
              Text(
                s.backendUnreachableTitle,
                style: Theme.of(context).textTheme.titleMedium,
                textAlign: TextAlign.center,
              ),
              const SizedBox(height: 8),
              Text(
                '${profile.serverUrl}\n($errorMessage)',
                style: Theme.of(context).textTheme.bodySmall,
                textAlign: TextAlign.center,
              ),
              const SizedBox(height: 16),
              FilledButton.icon(
                onPressed: _reload,
                icon: const Icon(Icons.refresh),
                label: Text(s.reloadButton),
              ),
            ],
          ),
        ),
      );
    }

    final ctrl = _controller;
    if (ctrl == null) {
      return const Center(child: CircularProgressIndicator());
    }
    return WebViewWidget(controller: ctrl);
  }
}

class _BackendToolbar extends StatelessWidget {
  final VoidCallback? onBack;
  final VoidCallback? onForward;
  final VoidCallback? onReload;

  const _BackendToolbar({
    this.onBack,
    this.onForward,
    this.onReload,
  });

  @override
  Widget build(BuildContext context) {
    final s = AppStringsScope.of(context);
    return Material(
      elevation: 1,
      child: Padding(
        padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 4),
        child: Row(
          children: <Widget>[
            const Spacer(),
            IconButton(
              tooltip: s.tooltipBack,
              onPressed: onBack,
              icon: const Icon(Icons.arrow_back),
            ),
            IconButton(
              tooltip: s.tooltipForward,
              onPressed: onForward,
              icon: const Icon(Icons.arrow_forward),
            ),
            IconButton(
              tooltip: s.tooltipReload,
              onPressed: onReload,
              icon: const Icon(Icons.refresh),
            ),
          ],
        ),
      ),
    );
  }
}

class _EmptyProfilesView extends StatelessWidget {
  final VoidCallback onCreateProfile;

  const _EmptyProfilesView({required this.onCreateProfile});

  @override
  Widget build(BuildContext context) {
    final s = AppStringsScope.of(context);
    return Center(
      child: Padding(
        padding: const EdgeInsets.all(24),
        child: Column(
          mainAxisSize: MainAxisSize.min,
          children: <Widget>[
            Icon(
              Icons.dns_outlined,
              size: 56,
              color: Theme.of(context).colorScheme.primary,
            ),
            const SizedBox(height: 16),
            Text(
              s.noServerConfiguredTitle,
              style: Theme.of(context).textTheme.titleMedium,
              textAlign: TextAlign.center,
            ),
            const SizedBox(height: 8),
            Text(
              s.noServerConfiguredBackendBody,
              textAlign: TextAlign.center,
            ),
            const SizedBox(height: 16),
            FilledButton.icon(
              onPressed: onCreateProfile,
              icon: const Icon(Icons.add),
              label: Text(s.configureServerButton),
            ),
          ],
        ),
      ),
    );
  }
}
