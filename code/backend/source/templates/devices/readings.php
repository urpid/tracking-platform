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
$hardware = $data['snapshot']['hardware'];
$firmware = $data['snapshot']['firmware'];
?>
<?= $view->render('tracking/telemetry-values', ['device' => $device, 'readings' => $data['readings'], 'modules' => $data['modules'] ?? [], 'position' => $data['overview']['position'], 'live_refresh' => false]) ?>
<?php if ($device->description !== null): ?><section class="panel"><p><?= $view->escape($device->description) ?></p></section><?php endif; ?>
<section class="panel">
    <h2><?= $view->text('tracks.title') ?></h2>
    <?= $view->render('tracking/track-list', ['device' => $device, 'tracks' => $data['tracks'] ?? [], 'offset' => 0, 'has_more' => $data['tracks_has_more'] ?? false, 'page_action' => ($view->locale === 'en' ? 'en/devices/' : 'de/geraete/') . $device->publicId . '/tracks']) ?>
</section>
<section class="panel">
    <h2><?= $view->text('devices.tracker_hardware') ?></h2>
    <?php if ($hardware === null): ?>
        <p><?= $view->text('devices.no_hardware_report_received_yet') ?></p>
    <?php else: ?>
        <dl class="data-list">
            <?php foreach ([['board_target', 'firmware.board'], ['board_revision', 'telemetry.hardware.board_revision_hyphenated'], ['mcu', 'telemetry.hardware.mcu'], ['reported_at', 'telemetry.hardware.reported_at']] as [$key, $labelKey]): ?>
                <?php if (isset($hardware[$key]) && is_scalar($hardware[$key]) && (string) $hardware[$key] !== ''): ?><dt><?= $view->escape($view->text($labelKey)) ?></dt><dd><?= $key === 'reported_at' ? $view->localTime((string) $hardware[$key]) : $view->escape((string) $hardware[$key]) ?></dd><?php endif; ?>
            <?php endforeach; ?>
        </dl>
    <?php endif; ?>
</section>
<section class="panel">
    <h2><?= $view->text('firmware.firmware') ?></h2>
    <?php if ($hardware !== null): ?>
        <dl class="data-list">
            <?php foreach ([['firmware_version', 'telemetry.hardware.version_in_hardware_report'], ['firmware_build', 'telemetry.hardware.build_in_hardware_report']] as [$key, $labelKey]): ?>
                <?php if (isset($hardware[$key]) && is_scalar($hardware[$key]) && (string) $hardware[$key] !== ''): ?><dt><?= $view->escape($view->text($labelKey)) ?></dt><dd><?= $view->escape((string) $hardware[$key]) ?></dd><?php endif; ?>
            <?php endforeach; ?>
        </dl>
    <?php endif; ?>
    <?php if ($firmware !== null && isset($firmware['installed_version']) && is_string($firmware['installed_version'])): ?><p><?= $view->text('devices.installed_version_reported_by_update') . $view->escape($firmware['installed_version']) ?></p><?php elseif (($hardware['firmware_version'] ?? '') === '' && ($hardware['firmware_build'] ?? '') === ''): ?><p><?= $view->text('devices.no_firmware_status_available_yet') ?></p><?php endif; ?>
</section>

