import 'package:flutter/material.dart';
import 'package:flutter/services.dart';

import '../../core/i18n/app_strings.dart';
import '../../core/legal/app_legal_notices.dart';
import '../../core/models/permissions_status.dart';
import '../../core/models/server_profile.dart';
import '../../core/state/app_state.dart';

/// Tab „Einstellungen“: Einzelne Server-Verbindung, Token, Parameter & Android-Berechtigungen.
class ProfilesTab extends StatefulWidget {
  static const String _appVersion = String.fromEnvironment(
    'APP_VERSION',
    defaultValue: '0.0.14',
  );

  final AppState state;
  final VoidCallback? onOpenLandingPage;

  const ProfilesTab({
    super.key,
    required this.state,
    this.onOpenLandingPage,
  });

  @override
  State<ProfilesTab> createState() => ProfilesTabState();
}

class ProfilesTabState extends State<ProfilesTab> {
  AppState get state => widget.state;

  Future<void> openProfileEditor({
    String? initialServerUrl,
    bool autoGenerateToken = false,
  }) {
    return _openProfileEditor(
      context,
      state.activeProfile,
      initialServerUrl: initialServerUrl,
      autoGenerateToken: autoGenerateToken,
    );
  }

  @override
  Widget build(BuildContext context) {
    final s = AppStringsScope.of(context);
    return ListenableBuilder(
      listenable: state,
      builder: (context, _) {
        final profile = state.activeProfile;
        final perms = state.permissions;

        return ListView(
          padding: const EdgeInsets.all(16),
          children: <Widget>[
            Text(
              s.serverConnectionHeading,
              style: Theme.of(context).textTheme.titleLarge,
            ),
            const SizedBox(height: 8),
            if (profile == null)
              Card(
                child: Padding(
                  padding: const EdgeInsets.all(16),
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: <Widget>[
                      Text(s.emptyServerCardDescription),
                      const SizedBox(height: 12),
                      FilledButton.icon(
                        key: const Key('add_profile_button'),
                        onPressed: () => _openProfileEditor(context, null),
                        icon: const Icon(Icons.add),
                        label: Text(s.configureServerButton),
                      ),
                    ],
                  ),
                ),
              )
            else
              Builder(
                builder: (context) {
                  final hasToken = state.hasTokenForProfile(profile.id);
                  final theme = Theme.of(context);
                  return Card(
                    child: Padding(
                      padding: const EdgeInsets.fromLTRB(16, 10, 8, 16),
                      child: Column(
                        crossAxisAlignment: CrossAxisAlignment.start,
                        children: <Widget>[
                          Row(
                            children: <Widget>[
                              Icon(
                                Icons.dns_outlined,
                                color: theme.colorScheme.primary,
                              ),
                              const SizedBox(width: 8),
                              Expanded(
                                child: Wrap(
                                  spacing: 6,
                                  runSpacing: 4,
                                  children: <Widget>[
                                    _SmallBadge(
                                      label: hasToken
                                          ? s.tokenSavedBadge
                                          : s.tokenMissingBadge,
                                      ok: hasToken,
                                    ),
                                    if (profile.isInsecureHttp)
                                      const _SmallBadge(
                                        label: 'HTTP',
                                        ok: false,
                                      ),
                                  ],
                                ),
                              ),
                              IconButton(
                                key: const Key('edit_profile_button'),
                                tooltip: s.editTooltip,
                                icon: const Icon(Icons.edit_outlined),
                                onPressed: () =>
                                    _openProfileEditor(context, profile),
                              ),
                              IconButton(
                                key: const Key('delete_profile_button'),
                                tooltip: s.resetTooltip,
                                icon: const Icon(Icons.delete_outline),
                                onPressed: () =>
                                    _confirmDelete(context, profile),
                              ),
                            ],
                          ),
                          Padding(
                            padding: const EdgeInsets.only(right: 8),
                            child: Text(
                              profile.serverUrl,
                              style: theme.textTheme.titleSmall,
                              maxLines: 2,
                              overflow: TextOverflow.ellipsis,
                            ),
                          ),
                          const SizedBox(height: 10),
                          Padding(
                            padding: const EdgeInsets.only(right: 8),
                            child: Wrap(
                              spacing: 6,
                              runSpacing: 6,
                              children: <Widget>[
                                _SmallBadge(
                                  label: s.sampleIntervalBadge(
                                    profile.intervalSeconds,
                                  ),
                                  ok: true,
                                ),
                                _SmallBadge(
                                  label: s.uploadIntervalBadge(
                                    profile.uploadIntervalSeconds,
                                  ),
                                  ok: true,
                                ),
                                _SmallBadge(
                                  label: s.maxAccuracyBadge(
                                    profile.maxAccuracyMeters,
                                  ),
                                  ok: true,
                                ),
                              ],
                            ),
                          ),
                        ],
                      ),
                    ),
                  );
                },
              ),
            const SizedBox(height: 16),
            _AppSettingsSection(state: state),
            const SizedBox(height: 16),
            _PermissionsSection(permissions: perms, state: state),
            const SizedBox(height: 16),
            Card(
              child: Padding(
                padding: const EdgeInsets.all(16),
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: <Widget>[
                    Row(
                      children: <Widget>[
                        Icon(
                          Icons.help_outline,
                          color: Theme.of(context).colorScheme.primary,
                        ),
                        const SizedBox(width: 8),
                        Expanded(
                          child: Text(
                            s.landingCardHeading,
                            style: Theme.of(context).textTheme.titleMedium,
                          ),
                        ),
                      ],
                    ),
                    const SizedBox(height: 6),
                    Text(s.landingCardBody),
                    const SizedBox(height: 10),
                    OutlinedButton.icon(
                      key: const Key('open_landing_page_button'),
                      onPressed: widget.onOpenLandingPage,
                      icon: const Icon(Icons.menu_book_outlined),
                      label: Text(s.openLandingPageButton),
                    ),
                  ],
                ),
              ),
            ),
            const SizedBox(height: 16),
            Card(
              child: Padding(
                padding: const EdgeInsets.all(16),
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: <Widget>[
                    Text(
                      s.aboutTitle,
                      style: Theme.of(context).textTheme.titleMedium,
                    ),
                    const SizedBox(height: 6),
                    Text(s.aboutMeta(ProfilesTab._appVersion)),
                    const SizedBox(height: 6),
                    Text(s.aboutBody),
                    const SizedBox(height: 10),
                    Wrap(
                      spacing: 8,
                      runSpacing: 8,
                      children: <Widget>[
                        OutlinedButton.icon(
                          key: const Key('show_terms_button'),
                          onPressed: () => _showLegalDialog(
                            context,
                            dialogKey: const Key('legal_terms_dialog'),
                            title: s.termsDialogTitle,
                            body: s.termsDialogBody,
                            closeLabel: s.closeButton,
                          ),
                          icon: const Icon(Icons.gavel_outlined),
                          label: Text(s.showTermsButton),
                        ),
                        OutlinedButton.icon(
                          key: const Key('show_privacy_button'),
                          onPressed: () => _showLegalDialog(
                            context,
                            dialogKey: const Key('legal_privacy_dialog'),
                            title: s.privacyDialogTitle,
                            body: s.privacyDialogBody,
                            closeLabel: s.closeButton,
                          ),
                          icon: const Icon(Icons.privacy_tip_outlined),
                          label: Text(s.showPrivacyButton),
                        ),
                        OutlinedButton.icon(
                          key: const Key('show_licenses_button'),
                          onPressed: () {
                            registerAppNativeLicenses();
                            showLicensePage(
                              context: context,
                              applicationName: 'JustWeird Tracking Platform',
                              applicationVersion: ProfilesTab._appVersion,
                            );
                          },
                          icon: const Icon(Icons.description_outlined),
                          label: Text(s.showLicensesButton),
                        ),
                      ],
                    ),
                  ],
                ),
              ),
            ),
          ],
        );
      },
    );
  }

  Future<void> _openProfileEditor(
    BuildContext context,
    ServerProfile? existing, {
    String? initialServerUrl,
    bool autoGenerateToken = false,
  }) async {
    final existingToken = existing != null
        ? await state.getToken(existing.id)
        : null;
    if (!context.mounted) return;
    final result = await showDialog<_ProfileEditorResult>(
      context: context,
      builder: (context) => _ProfileEditorDialog(
        existing: existing,
        existingToken: existingToken,
        initialServerUrl: initialServerUrl,
        autoGenerateToken: autoGenerateToken,
      ),
    );
    if (result == null) return;
    await state.saveProfile(
      result.profile,
      newToken: result.newToken,
      clearToken: result.clearToken,
    );
  }

  Future<void> _confirmDelete(
    BuildContext context,
    ServerProfile profile,
  ) async {
    final s = AppStringsScope.of(context);
    final confirmed = await showDialog<bool>(
      context: context,
      builder: (context) => AlertDialog(
        title: Text(s.resetDialogTitle),
        content: Text(s.resetDialogMessage),
        actions: <Widget>[
          TextButton(
            onPressed: () => Navigator.of(context).pop(false),
            child: Text(s.cancelButton),
          ),
          FilledButton(
            onPressed: () => Navigator.of(context).pop(true),
            child: Text(s.resetButton),
          ),
        ],
      ),
    );
    if (confirmed == true) {
      await state.deleteProfile(profile.id);
    }
  }

  Future<void> _showLegalDialog(
    BuildContext context, {
    required Key dialogKey,
    required String title,
    required String body,
    required String closeLabel,
  }) {
    return showDialog<void>(
      context: context,
      builder: (context) => AlertDialog(
        key: dialogKey,
        title: Text(title),
        content: SingleChildScrollView(child: Text(body)),
        actions: <Widget>[
          TextButton(
            onPressed: () => Navigator.of(context).pop(),
            child: Text(closeLabel),
          ),
        ],
      ),
    );
  }
}

class _AppSettingsSection extends StatelessWidget {
  final AppState state;

  const _AppSettingsSection({required this.state});

  @override
  Widget build(BuildContext context) {
    final s = AppStringsScope.of(context);
    final scheme = Theme.of(context).colorScheme;
    return Card(
      child: Padding(
        padding: const EdgeInsets.all(16),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: <Widget>[
            Row(
              children: <Widget>[
                Icon(Icons.language, color: scheme.primary),
                const SizedBox(width: 8),
                Text(
                  s.appSettingsHeading,
                  style: Theme.of(context).textTheme.titleMedium,
                ),
              ],
            ),
            const SizedBox(height: 10),
            Text(
              s.languageLabel,
              style: Theme.of(context).textTheme.bodyMedium?.copyWith(
                fontWeight: FontWeight.w600,
              ),
            ),
            const SizedBox(height: 2),
            Text(
              s.languageSubtitle,
              style: Theme.of(context).textTheme.bodySmall,
            ),
            const SizedBox(height: 12),
            SizedBox(
              width: double.infinity,
              child: SegmentedButton<AppLanguage>(
                key: const Key('app_language_selector'),
                showSelectedIcon: false,
                segments: <ButtonSegment<AppLanguage>>[
                  ButtonSegment<AppLanguage>(
                    value: AppLanguage.system,
                    label: Text(
                      s.languageSystemOption,
                      key: const Key('lang_option_system'),
                    ),
                  ),
                  ButtonSegment<AppLanguage>(
                    value: AppLanguage.en,
                    label: Text(
                      s.languageEnglishOption,
                      key: const Key('lang_option_en'),
                    ),
                  ),
                  ButtonSegment<AppLanguage>(
                    value: AppLanguage.de,
                    label: Text(
                      s.languageGermanOption,
                      key: const Key('lang_option_de'),
                    ),
                  ),
                ],
                selected: <AppLanguage>{state.appLanguage},
                onSelectionChanged: (selection) {
                  if (selection.isNotEmpty) {
                    state.setAppLanguage(selection.first);
                  }
                },
              ),
            ),
          ],
        ),
      ),
    );
  }
}

class _PermissionsSection extends StatelessWidget {
  final PermissionsStatus permissions;
  final AppState state;

  const _PermissionsSection({required this.permissions, required this.state});

  @override
  Widget build(BuildContext context) {
    final s = AppStringsScope.of(context);
    return Card(
      child: Padding(
        padding: const EdgeInsets.all(16),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: <Widget>[
            Row(
              mainAxisAlignment: MainAxisAlignment.spaceBetween,
              children: <Widget>[
                Expanded(
                  child: Text(
                    s.permissionsHeading,
                    style: Theme.of(context).textTheme.titleMedium,
                  ),
                ),
                IconButton(
                  tooltip: s.refreshStatusTooltip,
                  onPressed: state.refreshPermissions,
                  icon: const Icon(Icons.refresh),
                ),
              ],
            ),
            const SizedBox(height: 8),
            _PermissionRow(
              title: s.permForegroundTitle,
              statusText: permissions.fineLocation
                  ? s.permForegroundAllowed
                  : (permissions.coarseLocation
                        ? s.permForegroundApproximate
                        : s.permMissing),
              ok: permissions.fineLocation,
              actionLabel: s.allowButton,
              onAction: state.requestForegroundPermission,
            ),
            const Divider(height: 16),
            _PermissionRow(
              title: s.permBackgroundTitle,
              statusText: permissions.backgroundLocation
                  ? s.permBackgroundAllowed
                  : s.permBackgroundLimited,
              ok: permissions.backgroundLocation,
              actionLabel: s.allowAlwaysButton,
              actionKey: const Key('request_background_location_button'),
              onAction: permissions.fineLocation
                  ? () => _requestBackgroundPermissionWithDisclosure(context)
                  : null,
            ),
            const Divider(height: 16),
            _PermissionRow(
              title: s.permNotificationsTitle,
              statusText: permissions.notifications
                  ? s.permNotificationsAllowed
                  : s.permMissing,
              ok: permissions.notifications,
              actionLabel: s.allowButton,
              onAction: state.requestNotificationPermission,
            ),
            const Divider(height: 16),
            _PermissionRow(
              title: s.permBatteryTitle,
              statusText: permissions.batteryOptimizationIgnored
                  ? s.permBatteryUnrestricted
                  : s.permBatteryRestricted,
              ok: permissions.batteryOptimizationIgnored,
              actionLabel: s.batteryExemptButton,
              onAction: state.requestBatteryOptimizationExemption,
            ),
            const SizedBox(height: 10),
            Align(
              alignment: Alignment.centerRight,
              child: TextButton.icon(
                onPressed: state.openAppSettings,
                icon: const Icon(Icons.settings_outlined),
                label: Text(s.openAndroidAppSettingsButton),
              ),
            ),
          ],
        ),
      ),
    );
  }
  Future<void> _requestBackgroundPermissionWithDisclosure(
    BuildContext context,
  ) async {
    final s = AppStringsScope.of(context);
    final accepted = await showDialog<bool>(
      context: context,
      builder: (context) => AlertDialog(
        key: const Key('bg_disclosure_dialog'),
        title: Text(s.bgDisclosureTitle),
        content: SingleChildScrollView(child: Text(s.bgDisclosureBody)),
        actions: <Widget>[
          TextButton(
            key: const Key('bg_disclosure_cancel'),
            onPressed: () => Navigator.of(context).pop(false),
            child: Text(s.bgDisclosureDeclineButton),
          ),
          FilledButton(
            key: const Key('bg_disclosure_continue'),
            onPressed: () => Navigator.of(context).pop(true),
            child: Text(s.bgDisclosureContinueButton),
          ),
        ],
      ),
    );
    if (accepted == true) {
      await state.requestBackgroundPermission();
    }
  }
}

class _PermissionRow extends StatelessWidget {
  final String title;
  final String statusText;
  final bool ok;
  final String actionLabel;
  final Key? actionKey;
  final VoidCallback? onAction;

  const _PermissionRow({
    required this.title,
    required this.statusText,
    required this.ok,
    required this.actionLabel,
    this.actionKey,
    required this.onAction,
  });

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    return Row(
      children: <Widget>[
        Icon(
          ok ? Icons.check_circle : Icons.warning_amber_rounded,
          color: ok ? Colors.green.shade700 : scheme.error,
        ),
        const SizedBox(width: 10),
        Expanded(
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: <Widget>[
              Text(title, style: Theme.of(context).textTheme.bodyMedium),
              Text(statusText, style: Theme.of(context).textTheme.bodySmall),
            ],
          ),
        ),
        if (!ok)
          OutlinedButton(
            key: actionKey,
            onPressed: onAction,
            child: Text(actionLabel),
          ),
      ],
    );
  }
}

class _SmallBadge extends StatelessWidget {
  final String label;
  final bool ok;

  const _SmallBadge({required this.label, required this.ok});

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    return Container(
      padding: const EdgeInsets.symmetric(horizontal: 8, vertical: 2),
      decoration: BoxDecoration(
        color: ok ? scheme.secondaryContainer : scheme.errorContainer,
        borderRadius: BorderRadius.circular(12),
      ),
      child: Text(
        label,
        style: TextStyle(
          fontSize: 11,
          color: ok ? scheme.onSecondaryContainer : scheme.onErrorContainer,
        ),
      ),
    );
  }
}

class _ProfileEditorResult {
  final ServerProfile profile;
  final String? newToken;
  final bool clearToken;

  const _ProfileEditorResult({
    required this.profile,
    this.newToken,
    this.clearToken = false,
  });
}

class _ProfileEditorDialog extends StatefulWidget {
  final ServerProfile? existing;
  final String? existingToken;
  final String? initialServerUrl;
  final bool autoGenerateToken;

  const _ProfileEditorDialog({
    required this.existing,
    required this.existingToken,
    this.initialServerUrl,
    this.autoGenerateToken = false,
  });

  @override
  State<_ProfileEditorDialog> createState() => _ProfileEditorDialogState();
}

class _ProfileEditorDialogState extends State<_ProfileEditorDialog> {
  final _formKey = GlobalKey<FormState>();

  late final TextEditingController _urlController;
  late final TextEditingController _tokenController;
  late final TextEditingController _intervalController;
  late final TextEditingController _uploadIntervalController;
  late final TextEditingController _accuracyController;
  late final TextEditingController _warmupController;

  late bool _autoStartOnBoot;
  bool _tokenDraftNotice = false;
  bool _tokenCopiedNotice = false;
  bool _tokenChanged = false;

  @override
  void initState() {
    super.initState();
    final e = widget.existing;
    final existingToken = widget.existingToken?.trim() ?? '';
    final shouldAutoGenerateToken =
        widget.autoGenerateToken && existingToken.isEmpty;
    final initialToken = shouldAutoGenerateToken
        ? ServerProfile.generateDeviceToken()
        : existingToken;
    _urlController = TextEditingController(
      text: widget.initialServerUrl ?? e?.serverUrl ?? '',
    );
    _tokenController = TextEditingController(text: initialToken);
    _tokenChanged = shouldAutoGenerateToken;
    _tokenDraftNotice = shouldAutoGenerateToken;
    _intervalController = TextEditingController(
      text: (e?.intervalSeconds ?? ServerProfile.defaultIntervalSeconds)
          .toString(),
    );
    _uploadIntervalController = TextEditingController(
      text:
          (e?.uploadIntervalSeconds ??
                  ServerProfile.defaultUploadIntervalSeconds)
              .toString(),
    );
    _accuracyController = TextEditingController(
      text: (e?.maxAccuracyMeters ?? ServerProfile.defaultAccuracyMeters)
          .toString(),
    );
    _warmupController = TextEditingController(
      text: (e?.warmupSeconds ?? ServerProfile.defaultWarmupSeconds).toString(),
    );
    _autoStartOnBoot = e?.autoStartOnBoot ?? true;
  }

  @override
  void dispose() {
    _urlController.dispose();
    _tokenController.dispose();
    _intervalController.dispose();
    _uploadIntervalController.dispose();
    _accuracyController.dispose();
    _warmupController.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final s = AppStringsScope.of(context);
    final isEdit = widget.existing != null;
    return AlertDialog(
      title: Text(
        isEdit ? s.editServerDialogTitle : s.configureServerDialogTitle,
      ),
      content: SingleChildScrollView(
        child: Form(
          key: _formKey,
          child: Column(
            mainAxisSize: MainAxisSize.min,
            children: <Widget>[
              TextFormField(
                key: const Key('profile_url_field'),
                controller: _urlController,
                keyboardType: TextInputType.url,
                decoration: InputDecoration(
                  labelText: s.backendUrlLabel,
                  hintText: s.backendUrlHint,
                ),
                validator: (value) {
                  if (value == null ||
                      ServerProfile.normalizeServerUrl(value) == null) {
                    return s.backendUrlInvalid;
                  }
                  return null;
                },
              ),
              const SizedBox(height: 10),
              TextFormField(
                key: const Key('profile_token_field'),
                controller: _tokenController,
                readOnly: true,
                obscureText: false,
                minLines: 1,
                maxLines: 2,
                style: const TextStyle(fontFamily: 'monospace', fontSize: 13),
                decoration: InputDecoration(
                  labelText: s.deviceTokenLabel,
                  hintText: s.tokenEmptyHint,
                  suffixIcon: IconButton(
                    key: const Key('copy_token_button'),
                    tooltip: s.copyTokenTooltip,
                    icon: const Icon(Icons.copy_outlined),
                    onPressed: _tokenController.text.trim().isEmpty
                        ? null
                        : _copyToken,
                  ),
                ),
              ),
              const SizedBox(height: 6),
              Align(
                alignment: Alignment.centerLeft,
                child: OutlinedButton.icon(
                  key: const Key('generate_token_button'),
                  onPressed: _generateToken,
                  icon: const Icon(Icons.key, size: 18),
                  label: Text(s.generateTokenButton),
                ),
              ),
              if (_tokenDraftNotice || _tokenCopiedNotice)
                Padding(
                  padding: const EdgeInsets.only(top: 4),
                  child: Align(
                    alignment: Alignment.centerLeft,
                    child: Text(
                      _tokenCopiedNotice
                          ? s.tokenCopiedNotice
                          : s.tokenDraftNotice,
                      style: Theme.of(context).textTheme.bodySmall?.copyWith(
                        color: Theme.of(context).colorScheme.primary,
                      ),
                    ),
                  ),
                ),
              const SizedBox(height: 10),
              Row(
                children: <Widget>[
                  Expanded(
                    child: _NumberField(
                      controller: _intervalController,
                      label: s.sampleIntervalLabel,
                      min: ServerProfile.minIntervalSeconds,
                      max: ServerProfile.maxIntervalSeconds,
                    ),
                  ),
                  const SizedBox(width: 8),
                  Expanded(
                    child: _NumberField(
                      controller: _uploadIntervalController,
                      label: s.uploadIntervalLabel,
                      min: ServerProfile.minUploadIntervalSeconds,
                      max: ServerProfile.maxUploadIntervalSeconds,
                    ),
                  ),
                ],
              ),
              const SizedBox(height: 10),
              Row(
                children: <Widget>[
                  Expanded(
                    child: _NumberField(
                      controller: _accuracyController,
                      label: s.maxAccuracyLabel,
                      min: ServerProfile.minAccuracyMetersLimit,
                      max: ServerProfile.maxAccuracyMetersLimit,
                    ),
                  ),
                  const SizedBox(width: 8),
                  Expanded(
                    child: _NumberField(
                      controller: _warmupController,
                      label: s.warmupLabel,
                      min: ServerProfile.minWarmupSeconds,
                      max: ServerProfile.maxWarmupSeconds,
                    ),
                  ),
                ],
              ),
              const SizedBox(height: 6),
              SwitchListTile(
                contentPadding: EdgeInsets.zero,
                value: _autoStartOnBoot,
                onChanged: (v) => setState(() => _autoStartOnBoot = v),
                title: Text(s.autoStartOnBootTitle),
                subtitle: Text(s.autoStartOnBootSubtitle),
              ),
            ],
          ),
        ),
      ),
      actions: <Widget>[
        TextButton(
          onPressed: () => Navigator.of(context).pop(),
          child: Text(s.cancelButton),
        ),
        FilledButton(
          key: const Key('save_profile_button'),
          onPressed: _submit,
          child: Text(s.saveButton),
        ),
      ],
    );
  }

  void _generateToken() {
    final token = ServerProfile.generateDeviceToken();
    _tokenController.text = token;
    setState(() {
      _tokenChanged = true;
      _tokenDraftNotice = true;
      _tokenCopiedNotice = false;
    });
  }

  Future<void> _copyToken() async {
    final token = _tokenController.text.trim();
    if (token.isEmpty) return;
    await Clipboard.setData(ClipboardData(text: token));
    if (!mounted) return;
    setState(() {
      _tokenCopiedNotice = true;
    });
  }

  void _submit() {
    if (!(_formKey.currentState?.validate() ?? false)) return;
    final normalizedUrl = ServerProfile.normalizeServerUrl(_urlController.text);
    if (normalizedUrl == null) return;

    final id =
        widget.existing?.id ??
        'prof_${DateTime.now().microsecondsSinceEpoch.toString()}';
    final profile = ServerProfile(
      id: id,
      serverUrl: normalizedUrl,
      intervalSeconds:
          int.tryParse(_intervalController.text.trim()) ??
          ServerProfile.defaultIntervalSeconds,
      uploadIntervalSeconds:
          int.tryParse(_uploadIntervalController.text.trim()) ??
          ServerProfile.defaultUploadIntervalSeconds,
      maxAccuracyMeters:
          int.tryParse(_accuracyController.text.trim()) ??
          ServerProfile.defaultAccuracyMeters,
      warmupSeconds:
          int.tryParse(_warmupController.text.trim()) ??
          ServerProfile.defaultWarmupSeconds,
      autoStartOnBoot: _autoStartOnBoot,
    );

    final typedToken = _tokenController.text.trim();
    Navigator.of(context).pop(
      _ProfileEditorResult(
        profile: profile,
        newToken: _tokenChanged && typedToken.isNotEmpty ? typedToken : null,
        clearToken: false,
      ),
    );
  }
}

class _NumberField extends StatelessWidget {
  final TextEditingController controller;
  final String label;
  final int min;
  final int max;

  const _NumberField({
    required this.controller,
    required this.label,
    required this.min,
    required this.max,
  });

  @override
  Widget build(BuildContext context) {
    return TextFormField(
      controller: controller,
      keyboardType: TextInputType.number,
      decoration: InputDecoration(labelText: label),
      validator: (value) {
        final parsed = int.tryParse(value?.trim() ?? '');
        if (parsed == null || parsed < min || parsed > max) {
          return '$min–$max';
        }
        return null;
      },
    );
  }
}
