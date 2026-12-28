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
/** @var array{csrf: string, action: string, errors?: list<string>} $data */
?>
<section class="panel narrow">
    <h1><?= $view->text('auth.sign_out_question') ?></h1>
    <?php if (($data['errors'] ?? []) !== []): ?><div data-form-error role="alert"><ul><?php foreach ($data['errors'] as $error): ?><li><?= $view->escape($error) ?></li><?php endforeach; ?></ul></div><?php endif; ?>
    <form method="post" action="<?= $view->escape($data['action']) ?>">
        <input type="hidden" name="csrf_token" value="<?= $view->escape($data['csrf']) ?>">
        <button class="button" type="submit"><?= $view->text('auth.sign_out') ?></button>
    </form>
</section>
