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
/** @var array{csrf: string, values: array{name: string, description: string, owner_email: string}, errors: list<string>, action: string, owners: list<\TrackingPlatform\Users\UserRecord>, editing: bool, delete_action: string} $data */
?>
<section class="page-intro">
    <h1><?= $view->text($data['editing'] ? 'device_types.edit_title' : 'device_types.create_device_type') ?></h1>
</section>
<?php if ($data['errors'] !== []): ?><section class="panel" data-form-error role="alert"><ul><?php foreach ($data['errors'] as $error): ?><li><?= $view->escape($error) ?></li><?php endforeach; ?></ul></section><?php endif; ?>
<form class="panel narrow" method="post" action="<?= $view->escape($data['action']) ?>">
    <input type="hidden" name="csrf_token" value="<?= $view->escape($data['csrf']) ?>">
    <label for="device-type-name"><?= $view->text('device_types.device_type_name') ?></label>
    <input id="device-type-name" name="name" value="<?= $view->escape($data['values']['name']) ?>" required>
    <label for="device-type-description"><?= $view->text('device_types.description') ?></label>
    <textarea id="device-type-description" name="description"><?= $view->escape($data['values']['description']) ?></textarea>
    <label for="device-type-owner"><?= $view->text('device_types.owner_account') ?></label>
    <?php if ($data['editing']): ?>
        <input id="device-type-owner" value="<?= $view->escape($data['values']['owner_email']) ?>" readonly>
        <input type="hidden" name="owner_email" value="<?= $view->escape($data['values']['owner_email']) ?>">
    <?php else: ?>
        <select id="device-type-owner" name="owner_email" required>
            <option value=""><?= $view->text('device_types.select_account') ?></option>
            <?php foreach ($data['owners'] as $owner): ?><option value="<?= $view->escape($owner->email) ?>"<?= $owner->email === $data['values']['owner_email'] ? ' selected' : '' ?>><?= $view->escape($owner->email) ?></option><?php endforeach; ?>
        </select>
    <?php endif; ?>
    <button class="button" type="submit"><?= $view->text('common.save') ?></button>
</form>
<?php if ($data['editing']): ?>
<section class="panel danger-zone narrow">
    <h2><?= $view->text('device_types.delete_device_type') ?></h2>
    <p><?= $view->text('device_types.a_device_type_can_only_be_deleted_while_no_device') ?></p>
    <form method="post" action="<?= $view->escape($data['delete_action']) ?>">
        <input type="hidden" name="csrf_token" value="<?= $view->escape($data['csrf']) ?>">
        <button class="button danger" type="submit"><?= $view->text('device_types.delete_device_type') ?></button>
    </form>
</section>
<?php endif; ?>
