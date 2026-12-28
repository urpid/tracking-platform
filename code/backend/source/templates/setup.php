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
/** @var array{csrf: string, values: array<string, string>, terms_version: string, privacy_version: string, terms_url: string, privacy_url: string, error?: string} $data */
$defaults = [
    'environment' => 'production', 'base_url' => '', 'locale' => $view->locale,
    'mail_from' => '', 'database_host' => '', 'database_port' => '3306',
    'database_name' => '', 'database_user' => '', 'database_password' => '',
    'table_prefix' => 'tp_', 'drop_existing_tables' => '1', 'operator_email' => '', 'operator_password' => '',
    'operator_password_repeat' => '', 'terms_accepted' => '', 'privacy_accepted' => '',
];
$values = array_replace($defaults, is_array($data['values'] ?? null) ? $data['values'] : []);
$error = is_string($data['error'] ?? null) ? $data['error'] : '';
?>
<section class="page-intro">
    <p class="eyebrow">Tracking Platform</p>
    <h1><?= $view->text('setup.set_up_your_platform') ?></h1>
    <p><?= $view->text('setup.connect_the_database_and_create_your_first_operator_account') ?></p>
    <nav aria-label="<?= $view->text('auth.language') ?>">
        <a href="<?= $view->escape($view->route('installer', ['lang' => 'de'])) ?>" lang="de"><?= $view->text('language.de') ?></a> ·
        <a href="<?= $view->escape($view->route('installer', ['lang' => 'en'])) ?>" lang="en"><?= $view->text('language.en') ?></a>
    </nav>
</section>
<?php if ($error !== ''): ?>
    <section class="panel">
        <p data-form-error role="alert" aria-live="assertive"><?= $view->escape($error) ?></p>
    </section>
<?php endif; ?>
<form id="setup-form" class="setup-grid" method="post" action="<?= $view->escape($view->route('installer', ['lang' => $view->locale])) ?>">
    <input type="hidden" name="csrf_token" value="<?= $view->escape($data['csrf']) ?>">
    <input type="hidden" name="locale" value="<?= $view->escape($values['locale']) ?>">
    <fieldset class="panel">
        <legend><?= $view->text('setup.installation') ?></legend>
        <label for="environment"><?= $view->text('setup.environment') ?></label>
        <select id="environment" name="environment">
            <option value="production"<?= $values['environment'] === 'production' ? ' selected' : '' ?>><?= $view->text('setup.production') ?></option>
            <option value="development"<?= $values['environment'] === 'development' ? ' selected' : '' ?>><?= $view->text('setup.development') ?></option>
        </select>
        <p class="field-note"><?= $view->text('setup.environment_info_production') ?><br><?= $view->text('setup.environment_info_development') ?></p>
        <label for="base_url"><?= $view->text('setup.public_base_url') ?></label>
        <input id="base_url" name="base_url" type="url" value="<?= $view->escape($values['base_url']) ?>" placeholder="https://example.org/tracker/" required>
        <p class="field-note"><?= $view->text('setup.the_address_of_the_uploaded_server_directory_without_index_php') ?></p>
        <label for="mail_from"><?= $view->text('setup.sender_address_for_system_emails') ?></label>
        <input id="mail_from" name="mail_from" type="email" value="<?= $view->escape($values['mail_from']) ?>" autocomplete="off" required>
    </fieldset>
    <fieldset class="panel">
        <legend><?= $view->text('setup.database') ?></legend>
        <label for="database_host"><?= $view->text('setup.database_server') ?></label>
        <input id="database_host" name="database_host" value="<?= $view->escape($values['database_host']) ?>" autocomplete="off" required>
        <label for="database_port">Port</label>
        <input id="database_port" name="database_port" type="number" min="1" max="65535" value="<?= $view->escape($values['database_port']) ?>" required>
        <label for="database_name"><?= $view->text('setup.database_name') ?></label>
        <input id="database_name" name="database_name" value="<?= $view->escape($values['database_name']) ?>" autocomplete="off" required>
        <label for="database_user"><?= $view->text('setup.database_user') ?></label>
        <input id="database_user" name="database_user" value="<?= $view->escape($values['database_user']) ?>" autocomplete="off" required>
        <label for="database_password"><?= $view->text('setup.database_password') ?></label>
        <input id="database_password" name="database_password" type="password" value="<?= $view->escape($values['database_password']) ?>" autocomplete="off" required>
        <label for="table_prefix"><?= $view->text('setup.table_prefix') ?></label>
        <input id="table_prefix" name="table_prefix" value="<?= $view->escape($values['table_prefix']) ?>" maxlength="16" pattern="[a-z][a-z0-9_]{0,15}" required>
        <label class="checkbox-row"><input type="checkbox" id="drop_existing_tables" name="drop_existing_tables" value="1"<?= $values['drop_existing_tables'] === '1' ? ' checked' : '' ?>> <span><?= $view->text('setup.drop_existing_tables') ?></span></label>
    </fieldset>
    <fieldset class="panel">
        <legend><?= $view->text('setup.first_operator_account') ?></legend>
        <label for="operator_email"><?= $view->text('auth.email_address') ?></label>
        <input id="operator_email" name="operator_email" type="email" value="<?= $view->escape($values['operator_email']) ?>" autocomplete="username" required>
        <label for="operator_password"><?= $view->text('auth.password') ?></label>
        <input id="operator_password" name="operator_password" type="password" value="<?= $view->escape($values['operator_password']) ?>" autocomplete="new-password" minlength="12" required>
        <p class="field-note"><?= $view->text('setup.between_12_and_1024_characters') ?></p>
        <label for="operator_password_repeat"><?= $view->text('auth.repeat_password') ?></label>
        <input id="operator_password_repeat" name="operator_password_repeat" type="password" value="<?= $view->escape($values['operator_password_repeat']) ?>" autocomplete="new-password" minlength="12" required>
        <input type="hidden" name="terms_version" value="<?= $view->escape($data['terms_version']) ?>">
        <input type="hidden" name="privacy_version" value="<?= $view->escape($data['privacy_version']) ?>">
        <label class="checkbox-row"><input type="checkbox" name="terms_accepted" value="1"<?= $values['terms_accepted'] === '1' ? ' checked' : '' ?> required> <span><?= $view->text('auth.legal_terms_prefix') ?><a href="<?= $view->escape($data['terms_url']) ?>" target="_blank" rel="noopener"><?= $view->text('auth.legal_terms_link_label') ?></a><?= $view->text('auth.legal_terms_suffix') . $view->escape($data['terms_version']) . '.' ?></span></label>
        <label class="checkbox-row"><input type="checkbox" name="privacy_accepted" value="1"<?= $values['privacy_accepted'] === '1' ? ' checked' : '' ?> required> <span><?= $view->text('auth.legal_privacy_prefix') ?><a href="<?= $view->escape($data['privacy_url']) ?>" target="_blank" rel="noopener"><?= $view->text('auth.legal_privacy_link_label') ?></a><?= $view->text('auth.legal_privacy_suffix') . $view->escape($data['privacy_version']) . '.' ?></span></label>
    </fieldset>
    <div class="form-actions">
        <p><?= $view->text('setup.setup_is_automatically_locked_after_successful_installation') ?></p>
        <button class="button" type="submit"><?= $view->text('setup.set_up_platform') ?></button>
    </div>
</form>
<script src="assets/setup-form.js?v=1" defer></script>
