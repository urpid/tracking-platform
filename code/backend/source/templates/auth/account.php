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
/** @var array{csrf: string, user: \TrackingPlatform\Users\UserRecord, legal_current: bool, terms_version: string, privacy_version: string, terms_url: string, privacy_url: string, notice: string, errors: list<string>, action: string, preferred_locale: string} $data */
?>
<section class="page-intro">
    <p class="eyebrow"><?= $view->text('auth.account') ?></p>
    <h1><?= $view->escape($data['user']->email) ?></h1>
    <p><?= $view->text('auth.account_status') . $view->escape(match ($data['user']->status) { 'active' => $view->text('auth.active'), 'suspended' => $view->text('auth.suspended'), 'pending_verification' => $view->text('auth.verification_pending'), default => $data['user']->status }) ?></p>
</section>
<?php if ($data['notice'] !== ''): ?><section class="panel" role="status"><?= $view->escape($data['notice']) ?></section><?php endif; ?>
<?php if ($data['errors'] !== []): ?><section class="panel" data-form-error role="alert"><ul><?php foreach ($data['errors'] as $error): ?><li><?= $view->escape($error) ?></li><?php endforeach; ?></ul></section><?php endif; ?>
<?php if (!$data['legal_current']): ?>
    <section class="panel" role="status"><?= $view->text('auth.legal_consent_required_banner') ?></section>
    <section class="panel"><h2><?= $view->text('auth.accept_current_legal_documents') ?></h2><p><a href="<?= $view->escape($data['terms_url']) ?>" target="_blank" rel="noopener"><?= $view->text('auth.terms_of_use') ?></a> · <?= $view->text('auth.terms_version') . $view->escape($data['terms_version']) ?><br><a href="<?= $view->escape($data['privacy_url']) ?>" target="_blank" rel="noopener"><?= $view->text('auth.privacy_policy') ?></a> · <?= $view->text('auth.privacy_version') . $view->escape($data['privacy_version']) ?></p><form method="post" action="<?= $view->escape($data['action']) ?>"><input type="hidden" name="csrf_token" value="<?= $view->escape($data['csrf']) ?>"><input type="hidden" name="action" value="legal_accept"><input type="hidden" name="terms_version" value="<?= $view->escape($data['terms_version']) ?>"><input type="hidden" name="privacy_version" value="<?= $view->escape($data['privacy_version']) ?>"><label class="checkbox-row"><input type="checkbox" name="terms_accepted" value="1" required> <?= $view->text('auth.i_accept_the_terms_version_shown_above') ?></label><label class="checkbox-row"><input type="checkbox" name="privacy_accepted" value="1" required> <?= $view->text('auth.i_accept_the_privacy_version_shown_above') ?></label><button class="button" type="submit"><?= $view->text('auth.accept') ?></button></form></section>
<?php endif; ?>
<section class="panel">
    <h2><?= $view->text('auth.language') ?></h2>
    <form method="post" action="<?= $view->escape($data['action']) ?>">
        <input type="hidden" name="csrf_token" value="<?= $view->escape($data['csrf']) ?>"><input type="hidden" name="action" value="locale_change">
        <label for="preferred_locale"><?= $view->text('auth.display_language') ?></label>
        <select id="preferred_locale" name="locale"><option value="de"<?= $data['preferred_locale'] === 'de' ? ' selected' : '' ?>><?= $view->text('language.de') ?></option><option value="en"<?= $data['preferred_locale'] === 'en' ? ' selected' : '' ?>><?= $view->text('language.en') ?></option></select>
        <button class="button" type="submit"><?= $view->text('auth.save_language') ?></button>
    </form>
</section>
<section class="panel">
    <h2><?= $view->text('auth.change_password') ?></h2>
    <form method="post" action="<?= $view->escape($data['action']) ?>">
        <input type="hidden" name="csrf_token" value="<?= $view->escape($data['csrf']) ?>"><input type="hidden" name="action" value="password_change">
        <label for="account-current-password"><?= $view->text('auth.current_password') ?></label><input id="account-current-password" name="current_password" type="password" autocomplete="current-password" required>
        <label for="password"><?= $view->text('auth.new_password') ?></label><input id="password" name="password" type="password" minlength="12" autocomplete="new-password" required>
        <label for="password_confirmation"><?= $view->text('auth.repeat_new_password') ?></label><input id="password_confirmation" name="password_confirmation" type="password" minlength="12" autocomplete="new-password" required>
        <button class="button" type="submit"><?= $view->text('auth.change_password') ?></button>
    </form>
</section>
<section class="panel">
    <h2><?= $view->text('auth.other_sessions') ?></h2>
    <form method="post" action="<?= $view->escape($data['action']) ?>"><input type="hidden" name="csrf_token" value="<?= $view->escape($data['csrf']) ?>"><input type="hidden" name="action" value="revoke_sessions"><button class="button danger" type="submit"><?= $view->text('auth.sign_out_other_sessions') ?></button></form>
</section>
<section class="panel">
    <h2><?= $view->text('auth.change_email_address') ?></h2>
    <form method="post" action="<?= $view->escape($data['action']) ?>"><input type="hidden" name="csrf_token" value="<?= $view->escape($data['csrf']) ?>"><input type="hidden" name="action" value="email_change"><label for="new_email"><?= $view->text('auth.new_email_address') ?></label><input id="new_email" name="new_email" type="email" required><label for="email-current-password"><?= $view->text('auth.current_password') ?></label><input id="email-current-password" name="current_password" type="password" autocomplete="current-password" required><button class="button" type="submit"><?= $view->text('auth.send_confirmation_link') ?></button></form>
</section>
<section class="panel danger-zone">
    <h2><?= $view->text('auth.delete_account_permanently') ?></h2>
    <form method="post" action="<?= $view->escape($data['action']) ?>"><input type="hidden" name="csrf_token" value="<?= $view->escape($data['csrf']) ?>"><input type="hidden" name="action" value="delete_account"><label for="account-delete-password"><?= $view->text('auth.confirm_password') ?></label><input id="account-delete-password" name="current_password" type="password" autocomplete="current-password" required><button class="button danger" type="submit"><?= $view->text('auth.delete_account') ?></button></form>
</section>
