import 'package:flutter/material.dart';

import '../../core/i18n/app_strings.dart';
import '../../core/state/app_state.dart';

/// Zweisprachige Start- und Einrichtungsseite für Erststart und Wiederaufruf aus den Einstellungen.
class LandingPage extends StatelessWidget {
  final AppState state;
  final bool showBackButton;
  final VoidCallback? onBack;
  final VoidCallback onStartQuickAuth;
  final VoidCallback onStartCustomSetup;
  final VoidCallback onClose;

  const LandingPage({
    super.key = const Key('landing_page'),
    required this.state,
    required this.showBackButton,
    this.onBack,
    required this.onStartQuickAuth,
    required this.onStartCustomSetup,
    required this.onClose,
  });

  @override
  Widget build(BuildContext context) {
    final s = AppStringsScope.of(context);
    final theme = Theme.of(context);
    final scheme = theme.colorScheme;

    return Scaffold(
      appBar: AppBar(
        leading: showBackButton
            ? IconButton(
                key: const Key('landing_back_button'),
                tooltip: s.landingBackTooltip,
                icon: const Icon(Icons.arrow_back),
                onPressed: onBack,
              )
            : null,
        title: const Text('Tracking Platform'),
        actions: <Widget>[
          PopupMenuButton<AppLanguage>(
            key: const Key('landing_language_menu'),
            tooltip: s.languageLabel,
            icon: const Icon(Icons.language),
            initialValue: state.appLanguage,
            onSelected: state.setAppLanguage,
            itemBuilder: (context) => <PopupMenuEntry<AppLanguage>>[
              PopupMenuItem<AppLanguage>(
                key: const Key('landing_lang_system'),
                value: AppLanguage.system,
                child: Text(s.languageSystemOption),
              ),
              PopupMenuItem<AppLanguage>(
                key: const Key('landing_lang_en'),
                value: AppLanguage.en,
                child: Text(s.languageEnglishOption),
              ),
              PopupMenuItem<AppLanguage>(
                key: const Key('landing_lang_de'),
                value: AppLanguage.de,
                child: Text(s.languageGermanOption),
              ),
            ],
          ),
        ],
      ),
      body: SafeArea(
        child: ListView(
          padding: const EdgeInsets.all(16),
          children: <Widget>[
            Card(
              child: Padding(
                padding: const EdgeInsets.all(16),
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: <Widget>[
                    Row(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      children: <Widget>[
                        Icon(
                          Icons.location_on_outlined,
                          size: 28,
                          color: scheme.primary,
                        ),
                        const SizedBox(width: 10),
                        Expanded(
                          child: Text(
                            s.landingWelcomeTitle,
                            style: theme.textTheme.headlineSmall,
                          ),
                        ),
                      ],
                    ),
                    const SizedBox(height: 12),
                    Text(
                      s.landingIntroLead,
                      style: theme.textTheme.bodyMedium,
                    ),
                    const SizedBox(height: 12),
                    _LabeledRow(
                      badge: 'a',
                      title: s.landingOptionHostedTitle,
                      body: s.landingOptionHostedBody,
                    ),
                    const SizedBox(height: 10),
                    _LabeledRow(
                      badge: 'b',
                      title: s.landingOptionSelfHostTitle,
                      body: s.landingOptionSelfHostBody,
                    ),
                    const SizedBox(height: 14),
                    Container(
                      width: double.infinity,
                      padding: const EdgeInsets.all(12),
                      decoration: BoxDecoration(
                        color: scheme.surfaceContainerHighest,
                        borderRadius: BorderRadius.circular(12),
                      ),
                      child: Row(
                        crossAxisAlignment: CrossAxisAlignment.start,
                        children: <Widget>[
                          Icon(
                            Icons.info_outline,
                            size: 20,
                            color: scheme.onSurfaceVariant,
                          ),
                          const SizedBox(width: 8),
                          Expanded(
                            child: Text(
                              s.landingDevNotice,
                              style: theme.textTheme.bodySmall?.copyWith(
                                color: scheme.onSurfaceVariant,
                              ),
                            ),
                          ),
                        ],
                      ),
                    ),
                  ],
                ),
              ),
            ),
            const SizedBox(height: 12),
            Card(
              child: Padding(
                padding: const EdgeInsets.all(16),
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: <Widget>[
                    Row(
                      children: <Widget>[
                        Icon(Icons.checklist_rtl, color: scheme.primary),
                        const SizedBox(width: 8),
                        Expanded(
                          child: Text(
                            s.landingHowToTitle,
                            style: theme.textTheme.titleMedium,
                          ),
                        ),
                      ],
                    ),
                    const SizedBox(height: 14),
                    _LabeledSection(
                      badge: 'a',
                      child: Column(
                        crossAxisAlignment: CrossAxisAlignment.start,
                        children: <Widget>[
                          SizedBox(
                            width: double.infinity,
                            child: FilledButton.icon(
                              key: const Key('landing_quick_auth_button'),
                              onPressed: onStartQuickAuth,
                              icon: const Icon(Icons.flash_on_outlined),
                              label: Text(s.landingQuickAuthButton),
                            ),
                          ),
                          const SizedBox(height: 6),
                          Text(
                            s.landingQuickAuthDescription,
                            style: theme.textTheme.bodyMedium,
                          ),
                        ],
                      ),
                    ),
                    const SizedBox(height: 16),
                    _LabeledSection(
                      badge: 'b',
                      child: Column(
                        crossAxisAlignment: CrossAxisAlignment.start,
                        children: <Widget>[
                          SizedBox(
                            width: double.infinity,
                            child: OutlinedButton.icon(
                              key: const Key('landing_setup_custom_button'),
                              onPressed: onStartCustomSetup,
                              icon: const Icon(Icons.settings_outlined),
                              label: Text(s.landingSetupCustomButton),
                            ),
                          ),
                          const SizedBox(height: 10),
                          _LabeledRow(badge: '1', body: s.landingStepA),
                          const SizedBox(height: 8),
                          _LabeledRow(badge: '2', body: s.landingStepB),
                          const SizedBox(height: 8),
                          _LabeledRow(badge: '3', body: s.landingStepC),
                        ],
                      ),
                    ),
                    const Divider(height: 24),
                    SizedBox(
                      width: double.infinity,
                      child: TextButton.icon(
                        key: const Key('landing_close_button'),
                        onPressed: onClose,
                        icon: const Icon(Icons.close),
                        label: Text(s.landingCloseButton),
                      ),
                    ),
                  ],
                ),
              ),
            ),
          ],
        ),
      ),
    );
  }
}

class _LabeledSection extends StatelessWidget {
  final String badge;
  final Widget child;

  const _LabeledSection({
    required this.badge,
    required this.child,
  });

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final scheme = theme.colorScheme;
    return Row(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: <Widget>[
        Padding(
          padding: const EdgeInsets.only(top: 8),
          child: Container(
            width: 24,
            height: 24,
            alignment: Alignment.center,
            decoration: BoxDecoration(
              color: scheme.secondaryContainer,
              shape: BoxShape.circle,
            ),
            child: Text(
              badge,
              style: theme.textTheme.labelMedium?.copyWith(
                color: scheme.onSecondaryContainer,
                fontWeight: FontWeight.w700,
              ),
            ),
          ),
        ),
        const SizedBox(width: 10),
        Expanded(child: child),
      ],
    );
  }
}

class _LabeledRow extends StatelessWidget {
  final String badge;
  final String? title;
  final String body;

  const _LabeledRow({
    required this.badge,
    this.title,
    required this.body,
  });

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final scheme = theme.colorScheme;
    return Row(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: <Widget>[
        Container(
          width: 24,
          height: 24,
          alignment: Alignment.center,
          decoration: BoxDecoration(
            color: scheme.secondaryContainer,
            shape: BoxShape.circle,
          ),
          child: Text(
            badge,
            style: theme.textTheme.labelMedium?.copyWith(
              color: scheme.onSecondaryContainer,
              fontWeight: FontWeight.w700,
            ),
          ),
        ),
        const SizedBox(width: 10),
        Expanded(
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: <Widget>[
              if (title != null) ...<Widget>[
                Text(
                  title!,
                  style: theme.textTheme.bodyMedium?.copyWith(
                    fontWeight: FontWeight.w600,
                  ),
                ),
                const SizedBox(height: 2),
              ],
              Text(body, style: theme.textTheme.bodyMedium),
            ],
          ),
        ),
      ],
    );
  }
}
