import 'package:flutter/gestures.dart';
import 'package:flutter/material.dart';
import 'package:webview_flutter/webview_flutter.dart';

import '../../core/i18n/app_strings.dart';
import '../../core/models/server_profile.dart';
import '../../core/network/quick_auth_client.dart';
import '../../core/state/app_state.dart';

typedef QuickAuthLegalUrlOpener = Future<void> Function(
  BuildContext context,
  String url,
  String title,
);

typedef QuickAuthCookieApplier = Future<void> Function(
  String serverUrl,
  QuickAuthSessionCookies session,
);

/// Schlanke 1-Click-Setup-Maske (E-Mail, 1 Passwortfeld mit Ein-/Ausblenden, Backend-Legal-Links).
/// Erzeugt bei jedem neuen Öffnen sofort ein frisches `dvt_`-Device-Token.
class QuickAuthPage extends StatefulWidget {
  final AppState appState;
  final QuickAuthApi api;
  final VoidCallback onCompleted;
  final String initialServerUrl;
  final QuickAuthLegalUrlOpener? onOpenLegalUrl;
  final QuickAuthCookieApplier? onApplySessionCookies;
  final ValueChanged<String>? onTokenGenerated;

  const QuickAuthPage({
    super.key = const Key('quick_auth_page'),
    required this.appState,
    required this.api,
    required this.onCompleted,
    this.initialServerUrl = ServerProfile.hostedPlatformUrl,
    this.onOpenLegalUrl,
    this.onApplySessionCookies,
    this.onTokenGenerated,
  });

  @override
  State<QuickAuthPage> createState() => _QuickAuthPageState();
}

class _QuickAuthPageState extends State<QuickAuthPage> {
  final TextEditingController _emailController = TextEditingController();
  final TextEditingController _passwordController = TextEditingController();
  late final TextEditingController _serverController;
  final TapGestureRecognizer _termsRecognizer = TapGestureRecognizer();
  final TapGestureRecognizer _privacyRecognizer = TapGestureRecognizer();

  late final String _deviceToken;
  late String _serverUrl;
  bool _showServerEditor = false;
  bool _obscurePassword = true;
  bool _acceptedLegal = false;
  bool _loadingInfo = false;
  bool _submitting = false;
  bool _initialInfoRequested = false;
  BackendSetupInfo? _setupInfo;
  String? _infoError;
  String? _formError;

  @override
  void initState() {
    super.initState();
    _deviceToken = ServerProfile.generateDeviceToken();
    widget.onTokenGenerated?.call(_deviceToken);
    _serverUrl =
        ServerProfile.normalizeServerUrl(widget.initialServerUrl) ??
        ServerProfile.hostedPlatformUrl;
    _serverController = TextEditingController(text: _serverUrl);
  }

  @override
  void didChangeDependencies() {
    super.didChangeDependencies();
    if (!_initialInfoRequested) {
      _initialInfoRequested = true;
      _loadSetupInfo();
    }
  }

  @override
  void dispose() {
    _emailController.dispose();
    _passwordController.dispose();
    _serverController.dispose();
    _termsRecognizer.dispose();
    _privacyRecognizer.dispose();
    super.dispose();
  }

  Future<void> _loadSetupInfo() async {
    final s = AppStringsScope.of(context);
    final normalized = ServerProfile.normalizeServerUrl(_serverController.text);
    if (normalized == null) {
      setState(() {
        _setupInfo = null;
        _loadingInfo = false;
        _infoError = s.backendUrlInvalid;
      });
      return;
    }

    setState(() {
      _serverUrl = normalized;
      _loadingInfo = true;
      _infoError = null;
      _formError = null;
    });

    try {
      final info = await widget.api.fetchSetupInfo(
        normalized,
        locale: s.isGerman ? 'de' : 'en',
      );
      if (!mounted) return;
      setState(() {
        _setupInfo = info;
        _loadingInfo = false;
        _acceptedLegal = false;
      });
    } on QuickAuthException catch (exc) {
      if (!mounted) return;
      setState(() {
        _setupInfo = null;
        _loadingInfo = false;
        _infoError = s.translateQuickAuthError(exc.code);
      });
    } catch (_) {
      if (!mounted) return;
      setState(() {
        _setupInfo = null;
        _loadingInfo = false;
        _infoError = s.quickAuthInfoLoadError;
      });
    }
  }

  Future<void> _openLegalLink(String url, String title) async {
    if (url.trim().isEmpty) return;
    final opener = widget.onOpenLegalUrl;
    if (opener != null) {
      await opener(context, url, title);
      return;
    }
    if (!mounted) return;
    await showModalBottomSheet<void>(
      context: context,
      isScrollControlled: true,
      useSafeArea: true,
      builder: (sheetContext) => _LegalWebViewSheet(url: url, title: title),
    );
  }

  String _generateDeviceNameUtc() {
    final now = DateTime.now().toUtc();
    String two(int n) => n.toString().padLeft(2, '0');
    return 'Device-${now.year}${two(now.month)}${two(now.day)}-${two(now.hour)}${two(now.minute)}';
  }

  Future<void> _applyCookies(
    String serverUrl,
    QuickAuthSessionCookies session,
  ) async {
    final customApplier = widget.onApplySessionCookies;
    if (customApplier != null) {
      await customApplier(serverUrl, session);
      return;
    }
    final uri = Uri.tryParse(serverUrl);
    if (uri == null || uri.host.isEmpty) return;
    final manager = WebViewCookieManager();
    final path = session.cookiePath.isEmpty ? '/' : session.cookiePath;
    if (session.cookieName.isNotEmpty && session.cookieValue.isNotEmpty) {
      await manager.setCookie(
        WebViewCookie(
          name: session.cookieName,
          value: session.cookieValue,
          domain: uri.host,
          path: path,
        ),
      );
    }
    if (session.activityCookieName.isNotEmpty &&
        session.activityCookieValue.isNotEmpty) {
      await manager.setCookie(
        WebViewCookie(
          name: session.activityCookieName,
          value: session.activityCookieValue,
          domain: uri.host,
          path: path,
        ),
      );
    }
  }

  ServerProfile _buildOrReuseProfile(String normalizedUrl) {
    for (final existing in widget.appState.profiles) {
      if (ServerProfile.normalizeServerUrl(existing.serverUrl) ==
          normalizedUrl) {
        return existing;
      }
    }
    return ServerProfile(
      id: 'prof_${DateTime.now().microsecondsSinceEpoch}',
      serverUrl: normalizedUrl,
    );
  }

  Future<void> _submit() async {
    if (_submitting) return;
    if (_showServerEditor &&
        ServerProfile.normalizeServerUrl(_serverController.text) != _serverUrl) {
      await _loadSetupInfo();
      return;
    }
    final s = AppStringsScope.of(context);
    final info = _setupInfo;
    final email = _emailController.text.trim();
    final password = _passwordController.text;
    final minLength = info?.minPasswordLength ?? 8;

    if (info == null) {
      setState(() => _formError = _infoError ?? s.quickAuthInfoLoadError);
      return;
    }
    if (email.isEmpty || !email.contains('@') || email.length > 254) {
      setState(() => _formError = s.quickAuthEmailInvalid);
      return;
    }
    if (password.length < minLength) {
      setState(() => _formError = s.quickAuthPasswordTooShort(minLength));
      return;
    }
    if (!_acceptedLegal) {
      setState(() => _formError = s.quickAuthLegalRequiredError);
      return;
    }

    setState(() {
      _submitting = true;
      _formError = null;
    });

    try {
      final result = await widget.api.submitQuickAuth(
        serverUrl: _serverUrl,
        email: email,
        password: password,
        acceptedLegal: true,
        termsVersion: info.termsVersion,
        privacyVersion: info.privacyVersion,
        locale: s.isGerman ? 'de' : 'en',
        deviceToken: _deviceToken,
        deviceName: _generateDeviceNameUtc(),
      );

      final profile = _buildOrReuseProfile(_serverUrl);
      await widget.appState.saveProfile(profile, newToken: _deviceToken);
      await widget.appState.selectProfile(profile.id);
      await _applyCookies(_serverUrl, result.session);
      if (!mounted) return;
      Navigator.of(context).pop();
      widget.onCompleted();
    } on QuickAuthException catch (exc) {
      if (!mounted) return;
      if (exc.code == 'legal_consent_required') {
        setState(() {
          _submitting = false;
          _acceptedLegal = false;
          _formError = s.translateQuickAuthError(exc.code);
        });
        await _loadSetupInfo();
        return;
      }
      setState(() {
        _submitting = false;
        _formError = s.translateQuickAuthError(exc.code);
      });
    } catch (_) {
      if (!mounted) return;
      setState(() {
        _submitting = false;
        _formError = s.translateQuickAuthError('server_error');
      });
    }
  }

  @override
  Widget build(BuildContext context) {
    final s = AppStringsScope.of(context);
    final theme = Theme.of(context);
    final scheme = theme.colorScheme;
    final info = _setupInfo;
    final minLength = info?.minPasswordLength ?? 8;

    _termsRecognizer.onTap = info == null
        ? null
        : () => _openLegalLink(info.termsUrl, s.quickAuthLegalTermsLink);
    _privacyRecognizer.onTap = info == null
        ? null
        : () => _openLegalLink(info.privacyUrl, s.quickAuthLegalPrivacyLink);

    return Scaffold(
      appBar: AppBar(title: Text(s.quickAuthTitle)),
      body: SafeArea(
        child: ListView(
          padding: const EdgeInsets.all(16),
          children: <Widget>[
            Text(s.quickAuthSubtitle, style: theme.textTheme.bodyMedium),
            const SizedBox(height: 16),
            Card(
              child: Padding(
                padding: const EdgeInsets.all(12),
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: <Widget>[
                    Row(
                      children: <Widget>[
                        Expanded(
                          child: Text(
                            '${s.quickAuthServerLabel}: $_serverUrl',
                            style: theme.textTheme.bodySmall,
                            overflow: TextOverflow.ellipsis,
                          ),
                        ),
                        TextButton(
                          key: const Key('quick_auth_toggle_server_button'),
                          onPressed: _submitting
                              ? null
                              : () => setState(
                                    () => _showServerEditor = !_showServerEditor,
                                  ),
                          child: Text(s.quickAuthChangeServerButton),
                        ),
                      ],
                    ),
                    if (_showServerEditor) ...<Widget>[
                      const SizedBox(height: 8),
                      Row(
                        children: <Widget>[
                          Expanded(
                            child: TextField(
                              key: const Key('quick_auth_server_field'),
                              controller: _serverController,
                              enabled: !_submitting && !_loadingInfo,
                              keyboardType: TextInputType.url,
                              autocorrect: false,
                              decoration: InputDecoration(
                                labelText: s.backendUrlLabel,
                                hintText: s.backendUrlHint,
                                border: const OutlineInputBorder(),
                                isDense: true,
                              ),
                            ),
                          ),
                          const SizedBox(width: 8),
                          FilledButton.tonal(
                            key: const Key('quick_auth_load_server_button'),
                            onPressed: _submitting || _loadingInfo
                                ? null
                                : _loadSetupInfo,
                            child: Text(s.quickAuthReloadInfoButton),
                          ),
                        ],
                      ),
                    ],
                  ],
                ),
              ),
            ),
            const SizedBox(height: 12),
            if (_loadingInfo)
              Padding(
                padding: const EdgeInsets.symmetric(vertical: 8),
                child: Row(
                  children: <Widget>[
                    const SizedBox(
                      width: 16,
                      height: 16,
                      child: CircularProgressIndicator(strokeWidth: 2),
                    ),
                    const SizedBox(width: 10),
                    Expanded(child: Text(s.quickAuthLoadingInfo)),
                  ],
                ),
              ),
            if (_infoError != null)
              Container(
                margin: const EdgeInsets.only(bottom: 12),
                padding: const EdgeInsets.all(12),
                decoration: BoxDecoration(
                  color: scheme.errorContainer,
                  borderRadius: BorderRadius.circular(10),
                ),
                child: Row(
                  children: <Widget>[
                    Icon(Icons.error_outline, color: scheme.onErrorContainer),
                    const SizedBox(width: 8),
                    Expanded(
                      child: Text(
                        _infoError!,
                        style: TextStyle(color: scheme.onErrorContainer),
                      ),
                    ),
                    TextButton(
                      onPressed: _loadingInfo ? null : _loadSetupInfo,
                      child: Text(s.reloadButton),
                    ),
                  ],
                ),
              ),
            TextField(
              key: const Key('quick_auth_email_field'),
              controller: _emailController,
              enabled: !_submitting,
              keyboardType: TextInputType.emailAddress,
              textInputAction: TextInputAction.next,
              autofillHints: const <String>[AutofillHints.email],
              autocorrect: false,
              decoration: InputDecoration(
                labelText: s.quickAuthEmailLabel,
                border: const OutlineInputBorder(),
              ),
            ),
            const SizedBox(height: 12),
            TextField(
              key: const Key('quick_auth_password_field'),
              controller: _passwordController,
              enabled: !_submitting,
              obscureText: _obscurePassword,
              textInputAction: TextInputAction.done,
              autofillHints: const <String>[AutofillHints.password],
              autocorrect: false,
              enableSuggestions: false,
              onSubmitted: (_) => _submit(),
              decoration: InputDecoration(
                labelText: s.quickAuthPasswordLabel,
                helperText: s.quickAuthPasswordHelper(minLength),
                border: const OutlineInputBorder(),
                suffixIcon: IconButton(
                  key: const Key('quick_auth_toggle_password'),
                  tooltip: _obscurePassword
                      ? s.quickAuthShowPasswordTooltip
                      : s.quickAuthHidePasswordTooltip,
                  icon: Icon(
                    _obscurePassword
                        ? Icons.visibility_outlined
                        : Icons.visibility_off_outlined,
                  ),
                  onPressed: () =>
                      setState(() => _obscurePassword = !_obscurePassword),
                ),
              ),
            ),
            const SizedBox(height: 12),
            CheckboxListTile(
              key: const Key('quick_auth_legal_checkbox'),
              value: _acceptedLegal,
              contentPadding: EdgeInsets.zero,
              controlAffinity: ListTileControlAffinity.leading,
              onChanged: _submitting || info == null
                  ? null
                  : (value) => setState(() => _acceptedLegal = value == true),
              title: Text.rich(
                TextSpan(
                  style: theme.textTheme.bodyMedium,
                  children: <InlineSpan>[
                    TextSpan(text: s.quickAuthLegalPrefix),
                    TextSpan(
                      text: s.quickAuthLegalTermsLink,
                      style: TextStyle(
                        color: info == null ? scheme.outline : scheme.primary,
                        decoration: TextDecoration.underline,
                      ),
                      recognizer: _termsRecognizer,
                    ),
                    TextSpan(text: s.quickAuthLegalAnd),
                    TextSpan(
                      text: s.quickAuthLegalPrivacyLink,
                      style: TextStyle(
                        color: info == null ? scheme.outline : scheme.primary,
                        decoration: TextDecoration.underline,
                      ),
                      recognizer: _privacyRecognizer,
                    ),
                    TextSpan(text: s.quickAuthLegalSuffix),
                  ],
                ),
              ),
            ),
            if (_formError != null)
              Container(
                margin: const EdgeInsets.only(top: 8, bottom: 8),
                padding: const EdgeInsets.all(12),
                decoration: BoxDecoration(
                  color: scheme.errorContainer,
                  borderRadius: BorderRadius.circular(10),
                ),
                child: Row(
                  children: <Widget>[
                    Icon(Icons.error_outline, color: scheme.onErrorContainer),
                    const SizedBox(width: 8),
                    Expanded(
                      child: Text(
                        _formError!,
                        style: TextStyle(color: scheme.onErrorContainer),
                      ),
                    ),
                  ],
                ),
              ),
            const SizedBox(height: 16),
            SizedBox(
              width: double.infinity,
              child: FilledButton(
                key: const Key('quick_auth_submit_button'),
                onPressed: _submitting || _loadingInfo || info == null
                    ? null
                    : _submit,
                child: _submitting
                    ? Row(
                        mainAxisAlignment: MainAxisAlignment.center,
                        children: <Widget>[
                          const SizedBox(
                            width: 16,
                            height: 16,
                            child: CircularProgressIndicator(strokeWidth: 2),
                          ),
                          const SizedBox(width: 10),
                          Text(s.quickAuthSavingLabel),
                        ],
                      )
                    : Text(s.saveButton),
              ),
            ),
          ],
        ),
      ),
    );
  }
}

class _LegalWebViewSheet extends StatefulWidget {
  final String url;
  final String title;

  const _LegalWebViewSheet({required this.url, required this.title});

  @override
  State<_LegalWebViewSheet> createState() => _LegalWebViewSheetState();
}

class _LegalWebViewSheetState extends State<_LegalWebViewSheet> {
  late final WebViewController _controller;

  @override
  void initState() {
    super.initState();
    _controller = WebViewController()
      ..setJavaScriptMode(JavaScriptMode.unrestricted);
    final uri = Uri.tryParse(widget.url);
    if (uri != null) {
      _controller.loadRequest(uri);
    }
  }

  @override
  Widget build(BuildContext context) {
    final s = AppStringsScope.of(context);
    return SizedBox(
      height: MediaQuery.sizeOf(context).height * 0.85,
      child: Column(
        children: <Widget>[
          Padding(
            padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 8),
            child: Row(
              children: <Widget>[
                Expanded(
                  child: Text(
                    widget.title,
                    style: Theme.of(context).textTheme.titleMedium,
                    overflow: TextOverflow.ellipsis,
                  ),
                ),
                TextButton(
                  onPressed: () => Navigator.of(context).pop(),
                  child: Text(s.quickAuthLegalDialogClose),
                ),
              ],
            ),
          ),
          const Divider(height: 1),
          Expanded(child: WebViewWidget(controller: _controller)),
        ],
      ),
    );
  }
}
