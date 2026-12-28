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
$trackingBase = ($view->locale === 'en' ? 'en/devices/' : 'de/geraete/') . $device->publicId;
$back = is_string($data['back'] ?? null) ? $data['back'] : $view->route($trackingBase . ($view->locale === 'en' ? '/settings' : '/einstellungen'));
$firmware = is_array($data['snapshot']['firmware'] ?? null) ? $data['snapshot']['firmware'] : null;
$hardware = is_array($data['snapshot']['hardware'] ?? null) ? $data['snapshot']['hardware'] : null;
$canManage = ($data['can_manage'] ?? false) === true;
$compatibleReleases = is_array($data['compatible_releases'] ?? null) ? $data['compatible_releases'] : [];
$csrf = is_string($data['csrf'] ?? null) ? $data['csrf'] : '';
$firmwareAction = is_string($data['firmware_action'] ?? null) && $data['firmware_action'] !== '' ? $data['firmware_action'] : $view->route($trackingBase . '/firmware');
$refreshAction = is_string($data['refresh_action'] ?? null) ? $data['refresh_action'] : '';

$nonEmpty = static function (mixed $value): ?string {
    return is_string($value) && $value !== '' ? $value : null;
};

$hardwareHasNewerVersion = $hardware !== null
    && $firmware !== null
    && $nonEmpty($hardware['firmware_version'] ?? null) !== null
    && is_string($hardware['reported_at'] ?? null)
    && is_string($firmware['reported_at'] ?? null)
    && $hardware['reported_at'] > $firmware['reported_at'];

$hasHardwareFields = $hardware !== null && (
    $nonEmpty($hardware['firmware_version'] ?? null) !== null
    || $nonEmpty($hardware['firmware_build'] ?? null) !== null
    || $nonEmpty($hardware['board_target'] ?? null) !== null
    || $nonEmpty($hardware['board_revision'] ?? null) !== null
);

$firmwareState = null;
if ($firmware !== null && !$hardwareHasNewerVersion) {
    $firmwareState = [
        'version_label' => 'telemetry.hardware.installed_version',
        'version' => $nonEmpty($firmware['installed_version'] ?? null) ?? $nonEmpty($hardware['firmware_version'] ?? null),
        'board_target' => $nonEmpty($firmware['board_target'] ?? null) ?? $nonEmpty($hardware['board_target'] ?? null),
        'board_revision' => $nonEmpty($firmware['board_revision'] ?? null) ?? $nonEmpty($hardware['board_revision'] ?? null),
        'firmware_build' => $nonEmpty($firmware['firmware_build'] ?? null) ?? $nonEmpty($hardware['firmware_build'] ?? null),
        'reported_at' => $nonEmpty($firmware['reported_at'] ?? null),
    ];
} elseif ($hasHardwareFields) {
    $firmwareState = [
        'version_label' => 'telemetry.hardware.firmware_version',
        'version' => $nonEmpty($hardware['firmware_version'] ?? null),
        'board_target' => $nonEmpty($hardware['board_target'] ?? null),
        'board_revision' => $nonEmpty($hardware['board_revision'] ?? null),
        'firmware_build' => $nonEmpty($hardware['firmware_build'] ?? null),
        'reported_at' => $nonEmpty($hardware['reported_at'] ?? null),
    ];
}
?>
<section class="page-intro"><p class="eyebrow"><?= $view->text('devices.firmware_update') ?></p><h1><?= $view->escape($device->name) ?></h1></section>
<nav class="device-detail-nav" aria-label="<?= $view->text('activities.device_sections') ?>">
    <a class="button secondary" href="<?= $view->escape($back) ?>"><?= $view->text('common.back') ?></a>
</nav>
<div data-device-updates data-refresh-endpoint="<?= $view->escape($refreshAction) ?>">
<section class="panel">
    <h2><?= $view->text('devices.last_reported_firmware_state') ?></h2>
    <?php if ($firmwareState === null): ?>
        <p><?= $view->text('devices.no_firmware_status_available_yet') ?></p>
    <?php else: ?>
        <dl class="telemetry-list">
            <div><dt><?= $view->text($firmwareState['version_label']) ?></dt><dd><?= $view->escape($firmwareState['version'] ?? $view->text('activities.unknown')) ?></dd></div>
            <div><dt><?= $view->text('telemetry.hardware.board_type') ?></dt><dd><?= $view->escape($firmwareState['board_target'] ?? $view->text('activities.unknown')) ?></dd></div>
            <?php if ($firmwareState['board_revision'] !== null): ?><div><dt><?= $view->text('telemetry.hardware.board_revision') ?></dt><dd><?= $view->escape($firmwareState['board_revision']) ?></dd></div><?php endif; ?>
            <?php if ($firmwareState['firmware_build'] !== null): ?><div><dt><?= $view->text('telemetry.hardware.build_identifier') ?></dt><dd><?= $view->escape($firmwareState['firmware_build']) ?></dd></div><?php endif; ?>
            <div><dt><?= $view->text('telemetry.hardware.reported_at') ?></dt><dd><?= $view->localTime($firmwareState['reported_at'], 'millisecond', $view->text('activities.unknown')) ?></dd></div>
        </dl>
    <?php endif; ?>
</section>
<?php if ($canManage): ?>
<section class="panel">
    <h2><?= $view->text('devices.assign_firmware_update') ?></h2>
    <?php if ($compatibleReleases === []): ?>
        <p><?= $view->text('devices.no_published_compatible_release_is_available_for_the_reported_board') ?></p>
    <?php else: ?>
        <form method="post" action="<?= $view->escape($firmwareAction) ?>">
            <input type="hidden" name="csrf_token" value="<?= $view->escape($csrf) ?>">
            <label for="release_public_id"><?= $view->text('devices.published_release') ?></label>
            <select id="release_public_id" name="release_public_id" required>
                <option value=""><?= $view->text('devices.select_release') ?></option>
                <?php foreach ($compatibleReleases as $release): ?><option value="<?= $view->escape($release->publicId) ?>"><?= $view->escape($release->version . ' · ' . $release->boardTarget . ($release->boardRevision === '' ? '' : ' · ' . $release->boardRevision)) ?></option><?php endforeach; ?>
            </select>
            <label for="update_policy"><?= $view->text('devices.update_policy') ?></label>
            <select id="update_policy" name="update_policy"><option value="wifi_only"><?= $view->text('devices.install_only_over_known_wi_fi') ?></option><option value="any_network"><?= $view->text('devices.allow_the_current_connection') ?></option></select>
            <p class="field-note"><?= $view->text('devices.a_downgrade_may_require_manually_reconfiguring_the_tracker') ?></p>
            <button class="button" type="submit"><?= $view->text('devices.create_update_command') ?></button>
        </form>
    <?php endif; ?>
</section>
<?php endif; ?>
    <p class="error-hint" data-live-error hidden><?= $view->text('devices.the_refresh_failed_the_last_display_is_kept') ?></p>
    <section class="panel" data-updates-content><?= $view->render('devices/updates-list', $data) ?></section>
</div>
<script src="assets/live-refresh.js?v=3" defer></script>
<script src="assets/device-updates.js?v=2" defer></script>
