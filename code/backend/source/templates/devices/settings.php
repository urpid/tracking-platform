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
/** @var array<string, mixed> $data */
$device = $data['device'];
$currentDeviceTypeAvailable = false;
foreach ($data['device_types'] as $deviceType) {
    if ($deviceType->id === $device->deviceTypeId) {
        $currentDeviceTypeAvailable = true;
        break;
    }
}
$trackingBase = $view->locale === 'en' ? 'en/devices/' . $device->publicId : 'de/geraete/' . $device->publicId;
?>
<section class="page-intro"><p class="eyebrow"><?= $view->text('devices.device_settings') ?></p><h1><?= $view->escape($device->name) ?></h1></section>
<nav class="device-detail-nav" aria-label="<?= $view->text('activities.device_sections') ?>">
    <a class="button secondary" href="<?= $view->escape($view->route($trackingBase)) ?>"><?= $view->text('common.back') ?></a>
</nav>
<?php if ($data['can_manage']): ?>
<section class="panel">
    <h2><?= $view->text('devices.edit_device') ?></h2>
    <form method="post" action="<?= $view->escape($data['edit_action']) ?>">
        <input type="hidden" name="csrf_token" value="<?= $view->escape($data['csrf']) ?>">
        <label for="device-name"><?= $view->text('devices.device_name') ?></label>
        <input id="device-name" name="name" value="<?= $view->escape($device->name) ?>" required>
        <label for="device-description"><?= $view->text('device_types.description') ?></label>
        <textarea id="device-description" name="description"><?= $view->escape($device->description ?? '') ?></textarea>
        <?php if ($device->deviceTypeId !== null && !$currentDeviceTypeAvailable && $device->deviceTypeName !== null): ?>
            <p><?= $view->text('devices.device_type_assignment') . $view->escape($device->deviceTypeName) ?> <span class="field-note"><?= $view->text('devices.not_editable_for_this_account') ?></span></p>
        <?php else: ?>
            <label for="device_type_public_id"><?= $view->text('devices.device_type_optional') ?></label>
            <select id="device_type_public_id" name="device_type_public_id">
                <option value=""><?= $view->text('devices.no_device_type') ?></option>
                <?php foreach ($data['device_types'] as $deviceType): ?><option value="<?= $view->escape($deviceType->publicId) ?>"<?= $deviceType->id === $device->deviceTypeId ? ' selected' : '' ?>><?= $view->escape($deviceType->name) ?></option><?php endforeach; ?>
            </select>
        <?php endif; ?>
        <button class="button" type="submit"><?= $view->text('devices.save_changes') ?></button>
    </form>
</section>
<section class="panel">
    <h2><?= $view->text('devices.device_token') ?></h2>
    <p><?= $view->text('devices.the_full_token_is_shown_only_on_the_tracker_a') ?></p>
    <?php if ($data['token_prefix'] !== ''): ?><p role="status"><?= $view->text('devices.token_assigned_prefix') . $view->escape($data['token_prefix']) ?></p><?php endif; ?>
    <form id="token-assign-form" method="post" action="<?= $view->escape($data['token_action']) ?>">
        <input type="hidden" name="csrf_token" value="<?= $view->escape($data['csrf']) ?>">
        <label for="device_token"><?= $view->text('devices.device_token') ?></label>
        <input id="device_token" name="device_token" autocomplete="off" required<?= ($data['token_active'] ?? false) ? ' placeholder="' . $view->escape($view->text('devices.token_active_placeholder')) . '"' : '' ?>>
    </form>
    <div class="token-actions">
        <button class="button" type="submit" form="token-assign-form"><?= $view->text('devices.assign_token') ?></button>
        <form class="token-revoke-form" method="post" action="<?= $view->escape($data['token_revoke_action']) ?>">
            <input type="hidden" name="csrf_token" value="<?= $view->escape($data['csrf']) ?>">
            <button class="button danger" type="submit"><?= $view->text('devices.revoke_active_token') ?></button>
        </form>
    </div>
</section>
<?php if (is_array($data['track_configuration'] ?? null)): ?>
<?php $trackConfig = $data['track_configuration']; ?>
<section class="panel">
    <h2><?= $view->text('devices.track_configuration_settings') ?></h2>
    <p><?= $view->text('devices.track_configuration_explanation') ?></p>
    <form method="post" action="<?= $view->escape($data['track_configuration_action']) ?>">
        <input type="hidden" name="csrf_token" value="<?= $view->escape($data['csrf']) ?>">
        <label for="track-stopped-seconds"><?= $view->text('devices.track_stopped_seconds') ?></label>
        <input id="track-stopped-seconds" name="stopped_seconds" type="number" min="60" max="3600" step="1" value="<?= $view->escape((string) $trackConfig['stopped_seconds']) ?>" required>
        <label for="track-stillness-radius"><?= $view->text('devices.track_stillness_radius_meters') ?></label>
        <input id="track-stillness-radius" name="stillness_radius_meters" type="number" min="5" max="500" step="any" value="<?= $view->escape((string) $trackConfig['stillness_radius_meters']) ?>" required>
        <label for="track-minimum-movement"><?= $view->text('devices.track_minimum_movement_meters') ?></label>
        <input id="track-minimum-movement" name="minimum_movement_meters" type="number" min="10" max="5000" step="any" value="<?= $view->escape((string) $trackConfig['minimum_movement_meters']) ?>" required>
        <button class="button" type="submit"><?= $view->text('devices.save_changes') ?></button>
    </form>
</section>
<?php endif; ?>
<?php endif; ?>

<section class="panel"><h2><?= $view->text('devices.firmware_update') ?></h2><a class="button secondary" href="<?= $view->escape($view->route($trackingBase . '/firmware')) ?>"><?= $view->text('devices.firmware_state_and_updates') ?></a></section>

<section class="panel"><h2><?= $view->text('apn_data.apn_data') ?></h2><a class="button secondary" href="<?= $view->escape($view->route($trackingBase . '/apn-data')) ?>"><?= $view->text('apn_data.data_state_and_updates') ?></a></section>

<?php if ($data['can_manage']): ?>
<?php if (!empty($data['is_operator']) && is_array($data['operation_mode_configuration'] ?? null)): ?>
<?php $operationMode = $data['operation_mode_configuration']; ?>
<?php $operationModeLabels = [
    'off' => $view->text('devices.operation_mode_off'),
    'heartbeat' => $view->text('devices.operation_mode_heartbeat'),
    'debug' => $view->text('devices.operation_mode_debug'),
    'debug_awake' => $view->text('devices.operation_mode_debug_awake'),
]; ?>
<section class="panel">
    <h2><?= $view->text('devices.operation_mode_settings') ?></h2>
    <p><?= $view->text('devices.operation_mode_explanation') ?></p>
    <form method="post" action="<?= $view->escape($data['operation_mode_action']) ?>">
        <input type="hidden" name="csrf_token" value="<?= $view->escape($data['csrf']) ?>">
        <label for="operation-mode"><?= $view->text('devices.operation_mode') ?></label>
        <select id="operation-mode" name="operation_mode">
            <?php foreach ($operationModeLabels as $mode => $label): ?>
                <option value="<?= $mode ?>"<?= $operationMode['operation_mode'] === $mode ? ' selected' : '' ?>><?= $label ?></option>
            <?php endforeach; ?>
        </select>
        <button class="button" type="submit"><?= $view->text('devices.save_changes') ?></button>
    </form>
    <p role="status"><?= $view->text($operationMode['desired_revision'] === '0' ? 'devices.operation_mode_unconfirmed' : ($operationMode['desired_revision'] === $operationMode['applied_revision'] ? 'devices.operation_mode_confirmed' : 'devices.operation_mode_pending')) ?></p>
    <?php if (in_array($operationMode['command_status'] ?? null, ['failed', 'timed_out'], true) || ($operationMode['result_validation_status'] ?? null) === 'invalid'): ?>
        <p><?= $view->text('devices.operation_mode_last_attempt_failed') ?></p>
    <?php endif; ?>
    <p><?= $view->text('devices.operation_mode_applied') ?> <?= $operationMode['applied_operation_mode'] === null ? $view->text('devices.operation_mode_unknown') : $operationModeLabels[$operationMode['applied_operation_mode']] ?>.</p>
</section>
<?php endif; ?>
<section class="panel danger-zone">
    <h2><?= $view->text('devices.delete_device_permanently') ?></h2>
    <form method="post" action="<?= $view->escape($data['delete_action']) ?>">
        <input type="hidden" name="csrf_token" value="<?= $view->escape($data['csrf']) ?>">
        <button class="button danger" type="submit"><?= $view->text('devices.delete_device') ?></button>
    </form>
</section>
<?php endif; ?>
