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
/** @var array{csrf:string, plan:\TrackingPlatform\System\UpdatePlan|null, package_status:array{version:string,staged:?array{from_version:string,to_version:string,code_files:int,sql_files:int,package_sha256:string},active:bool,phase:?string,error:?string}|null, notice:string, errors:list<string>, apply_action:string} $data */
$status = $data['package_status'] ?? null;
$staged = $status['staged'] ?? null;
$active = $status['active'] ?? false;
$showLegacyMigrations = $data['plan'] !== null && !$active && $staged === null;
$legacyAction = $view->escape($data['apply_action']);
$phase = match ($status['phase'] ?? null) {
    'files' => $view->text('system_update.phase_files'),
    'migrations' => $view->text('system_update.phase_migrations'),
    'verify' => $view->text('system_update.phase_verify'),
    default => $status['phase'] ?? '',
};
?>
<section class="page-intro">
    <p class="eyebrow">System</p>
    <h1><?= $view->text('common.system_update') ?></h1>
    <p><?= $view->text('system_update.intro') ?></p>
</section>
<?php if ($data['notice'] !== ''): ?><section class="panel" role="status"><?= $view->escape($data['notice']) ?></section><?php endif; ?>
<?php if ($data['errors'] !== []): ?><section class="panel" data-form-error role="alert"><ul><?php foreach ($data['errors'] as $error): ?><li><?= $view->escape($error) ?></li><?php endforeach; ?></ul></section><?php endif; ?>

<?php if ($status !== null): ?>
<section class="panel">
    <h2><?= $view->text('system_update.backend_version') ?></h2>
    <p><code><?= $view->escape($status['version']) ?></code></p>
</section>

<?php if ($active): ?>
<section class="panel" aria-live="polite">
    <h2><?= $view->text('system_update.update_in_progress') ?></h2>
    <?php if ($phase !== ''): ?><p><?= $view->text('system_update.current_phase') ?>: <strong><?= $view->escape($phase) ?></strong></p><?php endif; ?>
    <p><?= $view->text('system_update.continue_instructions') ?></p>
    <form method="post" action="<?= $legacyAction ?>" class="panel narrow" data-form-feedback="off"<?= $data['errors'] === [] ? ' data-update-continue' : '' ?>>
        <input type="hidden" name="csrf_token" value="<?= $view->escape($data['csrf']) ?>">
        <input type="hidden" name="action" value="continue">
        <button class="button" type="submit"><?= $view->text('system_update.continue_update') ?></button>
    </form>
</section>
<?php elseif ($staged !== null): ?>
<section class="panel">
    <h2><?= $view->text('system_update.package_preview') ?></h2>
    <dl>
        <dt><?= $view->text('system_update.from_version') ?></dt><dd><code><?= $view->escape($staged['from_version']) ?></code></dd>
        <dt><?= $view->text('system_update.to_version') ?></dt><dd><code><?= $view->escape($staged['to_version']) ?></code></dd>
        <dt><?= $view->text('system_update.code_files') ?></dt><dd><?= $staged['code_files'] ?></dd>
        <dt><?= $view->text('system_update.sql_files') ?></dt><dd><?= $staged['sql_files'] ?></dd>
        <dt><?= $view->text('common.checksum') ?></dt><dd><code><?= $view->escape($staged['package_sha256']) ?></code></dd>
    </dl>
    <form method="post" action="<?= $legacyAction ?>" class="panel narrow">
        <input type="hidden" name="csrf_token" value="<?= $view->escape($data['csrf']) ?>">
        <input type="hidden" name="action" value="start">
        <input type="hidden" name="package_sha256" value="<?= $view->escape($staged['package_sha256']) ?>">
        <p class="field-note" role="note"><strong><?= $view->text('system_update.backup_recommended_label') ?></strong> <?= $view->text('system_update.backup_recommended_body') ?></p>
        <label class="checkbox-row"><input type="checkbox" name="confirm_update" value="1" required> <?= $view->text('system_update.confirm_package_update') ?></label>
        <button class="button" type="submit"><?= $view->text('system_update.start_update') ?></button>
    </form>
    <form method="post" action="<?= $legacyAction ?>">
        <input type="hidden" name="csrf_token" value="<?= $view->escape($data['csrf']) ?>">
        <input type="hidden" name="action" value="discard">
        <button class="button danger" type="submit"><?= $view->text('system_update.discard_package') ?></button>
    </form>
</section>
<?php else: ?>
<section class="panel">
    <h2><?= $view->text('system_update.upload_package') ?></h2>
    <form method="post" enctype="multipart/form-data" action="<?= $legacyAction ?>">
        <input type="hidden" name="csrf_token" value="<?= $view->escape($data['csrf']) ?>">
        <input type="hidden" name="action" value="upload">
        <label for="backend-update-package"><?= $view->text('system_update.zip_file') ?></label>
        <input id="backend-update-package" name="package" type="file" accept=".zip,application/zip" required>
        <button class="button" type="submit"><?= $view->text('system_update.check_package') ?></button>
    </form>
</section>
<?php endif; ?>
<?php endif; ?>

<?php if (isset($data['history'])): ?>
<?= $view->render('system/update-history', $data) ?>
<?php endif; ?>
<?php if ($active || isset($data['history'])): ?><script src="assets/backend-update.js?v=2" defer></script><?php endif; ?>
<?php if ($showLegacyMigrations): ?>
<section class="panel">
    <h2><?= $view->text('common.pending_migrations') ?></h2>
    <?php if ($data['plan']->pending === []): ?>
        <p><?= $view->text('common.the_database_is_up_to_date') ?></p>
    <?php else: ?>
        <ul>
            <?php foreach ($data['plan']->pending as $migration): ?>
                <li><?= $view->escape($migration['version']) ?> · <?= $view->escape($migration['filename']) ?> · <code><?= $view->escape($migration['checksum']) ?></code></li>
            <?php endforeach; ?>
        </ul>
        <?php if ($data['legacy_allowed'] ?? true): ?><form method="post" action="<?= $legacyAction ?>" class="panel narrow">
            <input type="hidden" name="csrf_token" value="<?= $view->escape($data['csrf']) ?>">
            <input type="hidden" name="action" value="legacy_migrate">
            <p class="field-note" role="note"><strong><?= $view->text('system_update.backup_recommended_label') ?></strong> <?= $view->text('system_update.backup_recommended_body') ?></p>
            <label class="checkbox-row"><input type="checkbox" name="confirm_update" value="1" required> <?= $view->text('common.i_confirm_that_the_pending_migrations_should_run_now') ?></label>
            <button class="button" type="submit"><?= $view->text('common.run_migrations') ?></button>
        </form><?php endif; ?>
    <?php endif; ?>
</section>
<?php endif; ?>
