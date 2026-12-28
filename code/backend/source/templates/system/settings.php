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
/** @var array{csrf: string, action: string, idle_days: string, absolute_days: string, from_address: string, from_name: string, cleanup_retention_days: string, notice: string, errors: list<string>} $data */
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
