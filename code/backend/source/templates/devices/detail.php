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
?>
<div data-device-live data-refresh-endpoint="<?= $view->escape($data['refresh_action'] ?? $view->route('api/v1/web/devices/' . $device->publicId . '/detail', ['lang' => $view->locale])) ?>">
    <div data-device-status><?= $view->render('devices/status', $data) ?></div>
    <nav class="device-detail-nav" aria-label="<?= $view->text('activities.device_sections') ?>">
        <a class="button secondary" href="<?= $view->escape($view->route($view->locale === 'en' ? 'en/devices' : 'de/geraete')) ?>"><?= $view->text('common.back') ?></a>
        <a class="button secondary" href="<?= $view->escape($view->route($trackingBase . '/tracks')) ?>"><?= $view->text('tracks.title') ?></a>
        <a class="button secondary" href="<?= $view->escape($view->route($trackingBase . ($view->locale === 'en' ? '/activities' : '/aktivitaeten'))) ?>"><?= $view->text('activities.title') ?></a>
        <a class="button secondary" href="<?= $view->escape($view->route($trackingBase . ($view->locale === 'en' ? '/telemetry' : '/telemetrie'))) ?>"><?= $view->text('telemetry.title') ?></a>
        <?php if ($data['can_manage']): ?><a class="button secondary" href="<?= $view->escape($view->route($trackingBase . ($view->locale === 'en' ? '/settings' : '/einstellungen'))) ?>"><?= $view->text('settings.title') ?></a><?php endif; ?>
    </nav>
    <p class="error-hint" data-live-error hidden><?= $view->text('devices.the_refresh_failed_the_last_display_is_kept') ?></p>
    <?= $view->render('tracking/map-panel', ['device' => $device, 'external_refresh' => true, 'track_navigation' => true, 'pending' => $data['pending'] ?? null]) ?>
</div>
<script src="assets/live-refresh.js?v=3" defer></script>
<script src="assets/device-detail.js?v=2" defer></script>
