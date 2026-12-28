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
/** @var array{csrf: string, form_issued_at: string, terms_version: string, privacy_version: string, terms_url: string, privacy_url: string, values: array<string, string>, errors: list<string>, action: string} $data */
?>
<section class="page-intro">
    <p class="eyebrow">Tracking Platform</p>
    <h1><?= $view->text('auth.create_an_account') ?></h1>
    <p><?= $view->text('auth.verify_your_email_address_before_using_the_platform') ?></p>
</section>
<?php if ($data['errors'] !== []): ?>
    <section class="panel" data-form-error role="alert">
        <ul><?php foreach ($data['errors'] as $error): ?><li><?= $view->escape($error) ?></li><?php endforeach; ?></ul>
    </section>
<?php endif; ?>
<form class="panel narrow" method="post" action="<?= $view->escape($data['action']) ?>">
    <input type="hidden" name="csrf_token" value="<?= $view->escape($data['csrf']) ?>">
    <input type="hidden" name="form_issued_at" value="<?= $view->escape($data['form_issued_at']) ?>">
    <input type="hidden" name="terms_version" value="<?= $view->escape($data['terms_version']) ?>">
    <input type="hidden" name="privacy_version" value="<?= $view->escape($data['privacy_version']) ?>">
    <label for="email"><?= $view->text('auth.email_address') ?></label>
    <input id="email" name="email" type="email" autocomplete="email" value="<?= $view->escape($data['values']['email']) ?>" required>
    <label for="password"><?= $view->text('auth.password') ?></label>
    <input id="password" name="password" type="password" autocomplete="new-password" minlength="12" required>
    <label for="password_confirmation"><?= $view->text('auth.repeat_password') ?></label>
    <input id="password_confirmation" name="password_confirmation" type="password" autocomplete="new-password" minlength="12" required>
    <label class="checkbox-row"><input type="checkbox" name="terms_accepted" value="1" required> <span><?= $view->text('auth.legal_terms_prefix') ?><a href="<?= $view->escape($data['terms_url']) ?>" target="_blank" rel="noopener"><?= $view->text('auth.legal_terms_link_label') ?></a><?= $view->text('auth.legal_terms_suffix') . $view->escape($data['terms_version']) . '.' ?></span></label>
    <label class="checkbox-row"><input type="checkbox" name="privacy_accepted" value="1" required> <span><?= $view->text('auth.legal_privacy_prefix') ?><a href="<?= $view->escape($data['privacy_url']) ?>" target="_blank" rel="noopener"><?= $view->text('auth.legal_privacy_link_label') ?></a><?= $view->text('auth.legal_privacy_suffix') . $view->escape($data['privacy_version']) . '.' ?></span></label>
    <label aria-hidden="true" style="position:absolute;left:-10000px;width:1px;height:1px;overflow:hidden;">
        Website <input name="website" tabindex="-1" autocomplete="off">
    </label>
    <button class="button" type="submit"><?= $view->text('auth.register') ?></button>
    <p class="field-note"><a href="<?= $view->escape($view->route($view->locale === 'en' ? 'en/login' : 'de/anmelden')) ?>"><?= $view->text('auth.go_to_sign_in') ?></a></p>
</form>
