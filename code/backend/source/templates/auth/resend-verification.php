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
/** @var array{csrf:string, form_issued_at:string, values:array<string,string>, errors:list<string>, action:string} $data */
?>
<section class="page-intro">
    <h1><?= $view->text('auth.request_another_verification_link') ?></h1>
    <p><?= $view->text('auth.another_message_can_be_requested_at_least_five_minutes_after') ?></p>
</section>
<?php if ($data['errors'] !== []): ?><section class="panel" data-form-error role="alert"><ul><?php foreach ($data['errors'] as $error): ?><li><?= $view->escape($error) ?></li><?php endforeach; ?></ul></section><?php endif; ?>
<form class="panel narrow" method="post" action="<?= $view->escape($data['action']) ?>">
    <input type="hidden" name="csrf_token" value="<?= $view->escape($data['csrf']) ?>">
    <input type="hidden" name="form_issued_at" value="<?= $view->escape($data['form_issued_at']) ?>">
    <label for="email"><?= $view->text('auth.email_address') ?></label>
    <input id="email" name="email" type="email" autocomplete="email" value="<?= $view->escape($data['values']['email']) ?>" required>
    <button class="button" type="submit"><?= $view->text('auth.request_link') ?></button>
    <p class="field-note"><a href="<?= $view->escape($view->route($view->locale === 'en' ? 'en/login' : 'de/anmelden')) ?>"><?= $view->text('auth.go_to_sign_in') ?></a></p>
</form>
