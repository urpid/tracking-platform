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
$job = $data['job'];
$base = ($view->locale === 'en' ? 'en/devices/' : 'de/geraete/') . $device->publicId;
?>
<section class="page-intro"><p class="eyebrow"><?= $view->text('tracking.adjustment') ?></p><h1><?= $view->escape($device->name) ?></h1></section>
<nav class="device-detail-nav" aria-label="<?= $view->text('activities.device_sections') ?>"><a class="button secondary" href="<?= $view->escape($view->route($base . '/tracks')) ?>"><?= $view->text('common.back') ?></a></nav>
<section class="panel" data-track-adjustment data-refresh-endpoint="<?= $view->escape($data['refresh_action']) ?>" data-single-result-label="<?= $view->text('tracking.adjustment_show_result') ?>" data-first-result-label="<?= $view->text('tracking.adjustment_first_track') ?>">
    <p role="status" data-adjustment-message><?= $view->escape($job['message']) ?></p>
    <p class="error-hint" data-live-error hidden><?= $view->text('devices.the_refresh_failed_the_last_display_is_kept') ?></p>
    <div data-adjustment-result-container<?= $job['result_url'] === null ? ' hidden' : '' ?>><div class="form-actions"><a class="button secondary" data-adjustment-result href="<?= $view->escape($job['result_url'] ?? '#') ?>"><?= $view->text(count($job['result_urls']) > 1 ? 'tracking.adjustment_first_track' : 'tracking.adjustment_show_result') ?></a><span data-adjustment-secondary-container<?= count($job['result_urls']) < 2 ? ' hidden' : '' ?>><a class="button secondary" data-adjustment-secondary href="<?= $view->escape($job['result_urls'][1] ?? '#') ?>"><?= $view->text('tracking.adjustment_second_track') ?></a></span></div></div>
</section>
<script src="assets/live-refresh.js?v=3" defer></script>
<script src="assets/track-adjustment.js?v=2" defer></script>
