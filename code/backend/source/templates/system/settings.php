<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    $scriptFilename = $_SERVER['SCRIPT_FILENAME'] ?? null;
    if (is_string($scriptFilename) && realpath($scriptFilename) === realpath(__FILE__)) {
        http_response_code(404);
        exit;
    }
}

/** @var \TrackingPlatform\Shared\View\View $view */
/** @var array{csrf: string, action: string, idle_days: string, absolute_days: string, from_address: string, from_name: string, cleanup_retention_days: string, legal: array{terms_version: string, privacy_version: string, terms_de: string, terms_en: string, privacy_de: string, privacy_en: string, imprint_de: string, imprint_en: string, has_imprint: bool}, legal_open: bool, legal_urls: array{terms_de: string, terms_en: string, privacy_de: string, privacy_en: string, imprint_de: string, imprint_en: string}, notice: string, errors: list<string>} $data */
$legal = $data['legal'];
$legalOpen = $data['legal_open'];
$legalUrls = $data['legal_urls'];
?>
<section class="page-intro">
    <h1><?= $view->text('configuration.title') ?></h1>
    <p><?= $view->text('configuration.intro') ?></p>
</section>
<?php if ($data['notice'] !== ''): ?><section class="panel" role="status"><?= $view->escape($data['notice']) ?></section><?php endif; ?>
<?php if ($data['errors'] !== []): ?><section class="panel" data-form-error role="alert"><ul><?php foreach ($data['errors'] as $error): ?><li><?= $view->escape($error) ?></li><?php endforeach; ?></ul></section><?php endif; ?>
<section class="panel">
    <form method="post" action="<?= $view->escape($data['action']) ?>">
        <input type="hidden" name="csrf_token" value="<?= $view->escape($data['csrf']) ?>">
        <input type="hidden" name="form_section" value="runtime">
        <h2><?= $view->text('configuration.session') ?></h2>
        <label for="idle_days"><?= $view->text('configuration.idle_days') ?></label>
        <input id="idle_days" name="idle_days" type="number" inputmode="decimal" step="any" min="0" required value="<?= $view->escape($data['idle_days']) ?>">
        <label for="absolute_days"><?= $view->text('configuration.absolute_days') ?></label>
        <input id="absolute_days" name="absolute_days" type="number" inputmode="decimal" step="any" min="0" required value="<?= $view->escape($data['absolute_days']) ?>">
        <h2><?= $view->text('configuration.mail') ?></h2>
        <label for="from_address"><?= $view->text('configuration.from_address') ?></label>
        <input id="from_address" name="from_address" type="email" autocomplete="off" required value="<?= $view->escape($data['from_address']) ?>">
        <label for="from_name"><?= $view->text('configuration.from_name') ?></label>
        <input id="from_name" name="from_name" type="text" autocomplete="off" required value="<?= $view->escape($data['from_name']) ?>">
        <h2><?= $view->text('configuration.cleanup') ?></h2>
        <label for="cleanup_retention_days"><?= $view->text('configuration.cleanup_retention_days') ?></label>
        <input id="cleanup_retention_days" name="cleanup_retention_days" type="number" inputmode="numeric" step="1" min="0" max="3650" required value="<?= $view->escape($data['cleanup_retention_days']) ?>">
        <p class="field-note"><?= $view->text('configuration.cleanup_retention_days_help') ?></p>
        <button class="button" type="submit"><?= $view->text('configuration.save') ?></button>
    </form>
</section>
<section class="panel" id="legal-settings">
    <form method="post" action="<?= $view->escape($data['action']) ?>" novalidate>
        <input type="hidden" name="csrf_token" value="<?= $view->escape($data['csrf']) ?>">
        <input type="hidden" name="form_section" value="legal">
        <h2><?= $view->text('configuration.legal_title') ?></h2>
        <p class="field-note"><?= $view->text('configuration.legal_intro') ?></p>
        <p class="field-note"><?= $view->text('configuration.legal_version_help') ?></p>

        <h3><?= $view->text('configuration.legal_terms_heading') ?></h3>
        <label for="terms_version"><?= $view->text('configuration.legal_terms_version') ?></label>
        <input id="terms_version" name="terms_version" type="text" maxlength="64" pattern="[A-Za-z0-9._-]{1,64}" required value="<?= $view->escape($legal['terms_version']) ?>">
        <p class="legal-preview-links">
            <a href="<?= $view->escape($legalUrls['terms_de']) ?>" target="_blank" rel="noopener"><?= $view->text('configuration.legal_preview_de') ?></a>
            · <a href="<?= $view->escape($legalUrls['terms_en']) ?>" target="_blank" rel="noopener"><?= $view->text('configuration.legal_preview_en') ?></a>
        </p>
        <details class="legal-doc-details"<?= $legalOpen ? ' open' : '' ?>>
            <summary><?= $view->text('configuration.legal_terms_de') ?></summary>
            <div class="legal-doc-body">
                <textarea id="terms_de" name="terms_de" class="legal-textarea" rows="10" aria-label="<?= $view->escape($view->text('configuration.legal_terms_de')) ?>" required><?= $view->escape($legal['terms_de']) ?></textarea>
            </div>
        </details>
        <details class="legal-doc-details"<?= $legalOpen ? ' open' : '' ?>>
            <summary><?= $view->text('configuration.legal_terms_en') ?></summary>
            <div class="legal-doc-body">
                <textarea id="terms_en" name="terms_en" class="legal-textarea" rows="10" aria-label="<?= $view->escape($view->text('configuration.legal_terms_en')) ?>" required><?= $view->escape($legal['terms_en']) ?></textarea>
            </div>
        </details>

        <h3><?= $view->text('configuration.legal_privacy_heading') ?></h3>
        <label for="privacy_version"><?= $view->text('configuration.legal_privacy_version') ?></label>
        <input id="privacy_version" name="privacy_version" type="text" maxlength="64" pattern="[A-Za-z0-9._-]{1,64}" required value="<?= $view->escape($legal['privacy_version']) ?>">
        <p class="legal-preview-links">
            <a href="<?= $view->escape($legalUrls['privacy_de']) ?>" target="_blank" rel="noopener"><?= $view->text('configuration.legal_preview_de') ?></a>
            · <a href="<?= $view->escape($legalUrls['privacy_en']) ?>" target="_blank" rel="noopener"><?= $view->text('configuration.legal_preview_en') ?></a>
        </p>
        <details class="legal-doc-details"<?= $legalOpen ? ' open' : '' ?>>
            <summary><?= $view->text('configuration.legal_privacy_de') ?></summary>
            <div class="legal-doc-body">
                <textarea id="privacy_de" name="privacy_de" class="legal-textarea" rows="12" aria-label="<?= $view->escape($view->text('configuration.legal_privacy_de')) ?>" required><?= $view->escape($legal['privacy_de']) ?></textarea>
            </div>
        </details>
        <details class="legal-doc-details"<?= $legalOpen ? ' open' : '' ?>>
            <summary><?= $view->text('configuration.legal_privacy_en') ?></summary>
            <div class="legal-doc-body">
                <textarea id="privacy_en" name="privacy_en" class="legal-textarea" rows="12" aria-label="<?= $view->escape($view->text('configuration.legal_privacy_en')) ?>" required><?= $view->escape($legal['privacy_en']) ?></textarea>
            </div>
        </details>

        <h3><?= $view->text('configuration.legal_imprint_heading') ?></h3>
        <p class="field-note"><?= $view->text('configuration.legal_imprint_help') ?></p>
        <?php if ($legal['has_imprint']): ?>
            <p class="legal-preview-links">
                <a href="<?= $view->escape($legalUrls['imprint_de']) ?>" target="_blank" rel="noopener"><?= $view->text('configuration.legal_preview_de') ?></a>
                · <a href="<?= $view->escape($legalUrls['imprint_en']) ?>" target="_blank" rel="noopener"><?= $view->text('configuration.legal_preview_en') ?></a>
            </p>
        <?php endif; ?>
        <details class="legal-doc-details"<?= $legalOpen ? ' open' : '' ?>>
            <summary>
                <span><?= $view->text('configuration.legal_imprint_de') ?></span>
                <span class="legal-doc-meta">(<?= $view->text(trim($legal['imprint_de']) !== '' ? 'configuration.legal_imprint_active' : 'configuration.legal_imprint_hidden') ?>)</span>
            </summary>
            <div class="legal-doc-body">
                <textarea id="imprint_de" name="imprint_de" class="legal-textarea" rows="8" aria-label="<?= $view->escape($view->text('configuration.legal_imprint_de')) ?>" placeholder="<?= $view->escape($view->text('configuration.legal_imprint_placeholder_de')) ?>"><?= $view->escape($legal['imprint_de']) ?></textarea>
            </div>
        </details>
        <details class="legal-doc-details"<?= $legalOpen ? ' open' : '' ?>>
            <summary>
                <span><?= $view->text('configuration.legal_imprint_en') ?></span>
                <span class="legal-doc-meta">(<?= $view->text(trim($legal['imprint_en']) !== '' ? 'configuration.legal_imprint_active' : 'configuration.legal_imprint_hidden') ?>)</span>
            </summary>
            <div class="legal-doc-body">
                <textarea id="imprint_en" name="imprint_en" class="legal-textarea" rows="8" aria-label="<?= $view->escape($view->text('configuration.legal_imprint_en')) ?>" placeholder="<?= $view->escape($view->text('configuration.legal_imprint_placeholder_en')) ?>"><?= $view->escape($legal['imprint_en']) ?></textarea>
            </div>
        </details>

        <button class="button" type="submit"><?= $view->text('configuration.legal_save') ?></button>
    </form>
</section>
