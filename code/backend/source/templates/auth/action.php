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
/** @var array{csrf: string, form_issued_at?: string, fragment: bool, action_kind: string, values: array<string, string>, errors: list<string>, action: string} $data */
?>
<script src="assets/auth.js?v=2" defer></script>
<section class="page-intro">
    <h1><?= $data['action_kind'] === 'reset' ? $view->text('auth.reset_your_password') : ($data['action_kind'] === 'email_change' ? $view->text('auth.confirm_email_change') : $view->text('auth.verify_email_address')) ?></h1>
    <p><?= $view->text('auth.the_action_runs_only_after_your_explicit_confirmation') ?></p>
</section>
<?php if ($data['errors'] !== []): ?><section class="panel" data-form-error role="alert"><ul><?php foreach ($data['errors'] as $error): ?><li><?= $view->escape($error) ?></li><?php endforeach; ?></ul></section><?php endif; ?>
<form class="panel narrow" method="post" action="<?= $view->escape($data['action']) ?>" data-fragment-action>
    <input type="hidden" name="csrf_token" value="<?= $view->escape($data['csrf']) ?>">
    <?php if (isset($data['form_issued_at'])): ?><input type="hidden" name="form_issued_at" value="<?= $view->escape($data['form_issued_at']) ?>"><?php endif; ?>
    <input type="hidden" name="token" value="" data-fragment-token>
    <?php if ($data['action_kind'] === 'reset'): ?>
        <label for="password"><?= $view->text('auth.new_password') ?></label>
        <input id="password" name="password" type="password" minlength="12" autocomplete="new-password" required>
        <label for="password_confirmation"><?= $view->text('auth.repeat_password') ?></label>
        <input id="password_confirmation" name="password_confirmation" type="password" minlength="12" autocomplete="new-password" required>
    <?php endif; ?>
    <button class="button" type="submit"><?= $view->text('common.confirm') ?></button>
    <p class="field-note" data-fragment-error hidden><?= $view->text('auth.the_link_token_could_not_be_read_from_the_address') ?></p>
</form>
