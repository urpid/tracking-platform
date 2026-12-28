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
/** @var array{csrf: string, values: array{name: string, description: string, owner_email: string, device_type_public_id: string, device_token: string}, errors: list<string>, action: string, owners: list<\TrackingPlatform\Users\UserRecord>, device_types: list<\TrackingPlatform\DeviceTypes\DeviceTypeRecord>, device_types_by_owner: array<string, list<\TrackingPlatform\DeviceTypes\DeviceTypeRecord>>} $data */
?>
<section class="page-intro">
    <h1><?= $view->text('devices.create_device') ?></h1>
</section>
<?php if ($data['errors'] !== []): ?><section class="panel" data-form-error role="alert"><ul><?php foreach ($data['errors'] as $error): ?><li><?= $view->escape($error) ?></li><?php endforeach; ?></ul></section><?php endif; ?>
<form class="panel narrow" method="post" action="<?= $view->escape($data['action']) ?>">
    <input type="hidden" name="csrf_token" value="<?= $view->escape($data['csrf']) ?>">
    <label for="name"><?= $view->text('devices.device_name') ?></label>
    <input id="name" name="name" value="<?= $view->escape($data['values']['name']) ?>" required>
    <label for="description"><?= $view->text('device_types.description') ?></label>
    <textarea id="description" name="description"><?= $view->escape($data['values']['description']) ?></textarea>
    <label for="owner_email"><?= $view->text('device_types.owner_account') ?></label>
    <select id="owner_email" name="owner_email" required>
        <?php foreach ($data['owners'] as $owner): ?><option value="<?= $view->escape($owner->email) ?>"<?= $owner->email === $data['values']['owner_email'] ? ' selected' : '' ?>><?= $view->escape($owner->email) ?></option><?php endforeach; ?>
    </select>
    <label for="device_type_public_id"><?= $view->text('devices.device_type_optional') ?></label>
    <select id="device_type_public_id" name="device_type_public_id">
        <option value=""><?= $view->text('devices.no_device_type') ?></option>
        <?php foreach ($data['device_types_by_owner'] as $ownerEmail => $deviceTypes): foreach ($deviceTypes as $deviceType): ?><option data-owner="<?= $view->escape($ownerEmail) ?>" value="<?= $view->escape($deviceType->publicId) ?>"<?= $deviceType->publicId === $data['values']['device_type_public_id'] ? ' selected' : '' ?>><?= $view->escape($deviceType->name) ?></option><?php endforeach; endforeach; ?>
    </select>
    <label for="device_token"><?= $view->text('devices.device_token_optional') ?></label>
    <input id="device_token" name="device_token" value="<?= $view->escape($data['values']['device_token'] ?? '') ?>" autocomplete="off">
    <p class="field-note"><?= $view->text('devices.device_token_create_hint') ?></p>
    <button class="button" type="submit"><?= $view->text('common.save') ?></button>
</form>
<script src="assets/device-type-form.js?v=2" defer></script>
