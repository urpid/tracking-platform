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
/** @var array{csrf: string, form_issued_at: string, values: array<string, string>, errors: list<string>, action: string, notice?: string} $data */
?>
<section class="page-intro">
    <p class="eyebrow">Tracking Platform</p>
    <h1><?= $view->text('auth.sign_in') ?></h1>
</section>
<?php if (($data['notice'] ?? '') !== ''): ?>
    <section class="panel" role="status"><p><?= $view->escape($data['notice']) ?></p></section>
<?php endif; ?>
<?php if ($data['errors'] !== []): ?>
    <section class="panel" data-form-error role="alert"><ul><?php foreach ($data['errors'] as $error): ?><li><?= $view->escape($error) ?></li><?php endforeach; ?></ul></section>
<?php endif; ?>
<form class="panel narrow" method="post" action="<?= $view->escape($data['action']) ?>">
    <input type="hidden" name="csrf_token" value="<?= $view->escape($data['csrf']) ?>">
    <input type="hidden" name="form_issued_at" value="<?= $view->escape($data['form_issued_at']) ?>">
    <label for="email"><?= $view->text('auth.email_address') ?></label>
    <input id="email" name="email" type="email" autocomplete="username" value="<?= $view->escape($data['values']['email']) ?>" required>
    <label for="password"><?= $view->text('auth.password') ?></label>
    <input id="password" name="password" type="password" autocomplete="current-password" required>
    <button class="button" type="submit"><?= $view->text('auth.sign_in') ?></button>
    <p class="field-note"><a href="<?= $view->escape($view->route($view->locale === 'en' ? 'en/forgot-password' : 'de/passwort-vergessen')) ?>"><?= $view->text('auth.forgot_your_password') ?></a></p>
    <p class="field-note"><a href="<?= $view->escape($view->route($view->locale === 'en' ? 'en/resend-verification' : 'de/bestaetigungslink-anfordern')) ?>"><?= $view->text('auth.request_another_verification_link') ?></a></p>
    <p class="field-note"><a href="<?= $view->escape($view->route($view->locale === 'en' ? 'en/register' : 'de/registrieren')) ?>"><?= $view->text('auth.create_an_account') ?></a></p>
</form>
