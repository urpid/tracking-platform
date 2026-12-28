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
$reportLabels = [
    'hardware_instance' => 'telemetry.hardware.hardware_instance',
    'board_target' => 'telemetry.hardware.board_type',
    'board_revision' => 'telemetry.hardware.board_revision',
    'mcu' => 'telemetry.hardware.mcu',
    'mcu_revision' => 'telemetry.hardware.mcu_revision',
    'flash_bytes' => 'telemetry.hardware.flash_size_bytes',
    'psram_bytes' => 'telemetry.hardware.psram_size_bytes',
    'modem' => 'telemetry.hardware.modem_model',
    'modem_firmware' => 'telemetry.hardware.modem_firmware',
    'firmware_version' => 'telemetry.hardware.firmware_version',
    'firmware_build' => 'telemetry.hardware.build_identifier',
    'history_evidence' => 'telemetry.hardware.history_evidence',
    'installed_version' => 'telemetry.hardware.installed_version',
    'reported_at' => 'telemetry.hardware.reported_at',
    'rollback' => 'telemetry.hardware.rollback',
];
$trackingBase = ($view->locale === 'en' ? 'en/devices/' : 'de/geraete/') . $device->publicId;
?>
<section class="page-intro">
    <p class="eyebrow"><?= $view->text('tracking.telemetry_and_hardware') ?></p>
    <h1><?= $view->escape($device->name) ?></h1>
</section>
<nav class="device-detail-nav" aria-label="<?= $view->text('activities.device_sections') ?>">
    <a class="button secondary" href="<?= $view->escape($view->route($trackingBase)) ?>"><?= $view->text('common.back') ?></a>
</nav>
<section class="panel" id="telemetry-settings">
    <h2><?= $view->text('tracking.telemetry_modules') ?></h2>
    <p><?= $view->text('tracking.activation_and_thresholds_apply_only_to_this_device_and_require') ?></p>
    <?php if (($data['modules'][0]['manageable'] ?? false) === true): ?>
        <form class="telemetry-setting" method="post" action="<?= $view->escape($data['settings_action']) ?>">
            <input type="hidden" name="csrf_token" value="<?= $view->escape($data['csrf']) ?>">
            <?php foreach ($data['modules'] as $index => $module): ?>
                <input type="hidden" name="modules[<?= $index ?>][key]" value="<?= $view->escape($module['key']) ?>">
                <input type="hidden" name="modules[<?= $index ?>][settings_json]" value="<?= $view->escape(json_encode($module['settings'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) ?>">
                <label class="checkbox-row"><input type="checkbox" name="modules[<?= $index ?>][enabled]" value="1" <?= $module['enabled'] ? 'checked' : '' ?>> <?= $view->escape($module['metadata']['label']) ?> — <?= $view->escape($module['metadata']['description']) ?></label>
            <?php endforeach; ?>
            <button class="button" type="submit"><?= $view->text('common.save') ?></button>
        </form>
    <?php else: ?>
        <?php foreach ($data['modules'] as $module): ?>
            <p><strong><?= $view->escape($module['metadata']['label']) ?></strong> — <?= $view->escape($module['metadata']['description']) ?>: <?= $module['enabled'] ? $view->text('tracking.enabled') : $view->text('tracking.disabled') ?></p>
        <?php endforeach; ?>
    <?php endif; ?>
</section>
<?= $view->render('tracking/telemetry-values', ['device' => $device, 'readings' => $data['readings'], 'modules' => $data['modules'], 'position' => $data['position'], 'telemetry_endpoint' => $data['telemetry_endpoint']]) ?>
<section class="panel">
    <h2><?= $view->text('tracking.hardware') ?></h2>
    <?php if ($data['hardware']['hardware'] === null): ?>
        <p><?= $view->text('tracking.no_hardware_report_available_yet') ?></p>
    <?php else: ?>
        <dl class="telemetry-list">
            <?php foreach ($data['hardware']['hardware']->values as $key => $value): $label = isset($reportLabels[$key]) ? $view->text($reportLabels[$key]) : (string) $key; ?>
                <div><dt><?= $view->escape($label) ?></dt><dd><?= $view->escape($value === null ? $view->text('activities.unknown') : (string) $value) ?></dd></div>
            <?php endforeach; ?>
            <div><dt><?= $view->text('telemetry.hardware.reported_at') ?></dt><dd><?= $view->localTime($data['hardware']['hardware']->reportedAt, 'millisecond', $view->text('activities.unknown')) ?></dd></div>
        </dl>
    <?php endif; ?>
</section>
<section class="panel">
    <h2><?= $view->text('tracking.firmware_state_reported_by_update') ?></h2>
    <?php if ($data['hardware']['firmware'] === null): ?>
        <p><?= $view->text('devices.no_firmware_status_available_yet') ?></p>
    <?php else: ?>
        <dl class="telemetry-list">
            <?php foreach ($data['hardware']['firmware'] as $key => $value): $label = isset($reportLabels[$key]) ? $view->text($reportLabels[$key]) : (string) $key; ?>
                <div><dt><?= $view->escape($label) ?></dt><dd><?= $key === 'reported_at' ? $view->localTime(is_string($value) ? $value : null, 'millisecond', $view->text('activities.unknown')) : $view->escape($value === null ? $view->text('activities.unknown') : (string) $value) ?></dd></div>
            <?php endforeach; ?>
        </dl>
    <?php endif; ?>
</section>
