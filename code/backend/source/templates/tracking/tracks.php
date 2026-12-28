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
$base = ($view->locale === 'en' ? 'en/devices/' : 'de/geraete/') . $device->publicId;
$api = 'api/v1/web/devices/' . $device->publicId;
$initial = $data['initial_track'] ?? null;
?>
<section class="page-intro"><p class="eyebrow"><?= $view->text('tracks.title') ?></p><h1><?= $view->escape($device->name) ?></h1></section>
<nav class="device-detail-nav" aria-label="<?= $view->text('activities.device_sections') ?>"><a class="button secondary" href="<?= $view->escape($view->route($base)) ?>"><?= $view->text('common.back') ?></a></nav>
<link rel="stylesheet" href="assets/vendor/leaflet/leaflet.css">
<link rel="stylesheet" href="assets/track-browser.css?v=4">
<section data-track-browser data-day-endpoint="<?= $view->escape($view->route($api . '/track-day')) ?>" data-calendar-endpoint="<?= $view->escape($view->route($api . '/track-days')) ?>" data-track-api-base="<?= $view->escape($api . '/tracks') ?>" data-csrf="<?= $view->escape($data['csrf'] ?? '') ?>" data-can-manage="<?= ($data['can_manage'] ?? false) ? 'true' : 'false' ?>" data-initial-track="<?= $view->escape(json_encode($initial, JSON_THROW_ON_ERROR)) ?>">
    <div class="track-day-controls">
        <button class="button secondary" type="button" data-track-day-next disabled aria-label="<?= $view->text('client.track_next_day') ?>">‹</button>
        <button class="button secondary track-date-field" type="button" data-track-day disabled aria-haspopup="dialog"><?= $view->text('client.track_select_day') ?></button>
        <button class="button secondary" type="button" data-track-day-previous disabled aria-label="<?= $view->text('client.track_previous_day') ?>">›</button>
    </div>
    <p data-track-pending role="status" hidden><?= $view->text('client.track_loading') ?></p>
    <p class="error-hint" data-track-error role="alert" hidden></p>
    <button class="button secondary" type="button" data-track-reload hidden><?= $view->text('client.track_reload') ?></button>
    <p class="error-hint" data-track-invalid hidden><?= $view->text('client.track_incomplete') ?></p>
    <p data-track-empty hidden><?= $view->text('tracking.no_tracks_available_yet') ?></p>
    <noscript><p><?= $view->text('client.track_javascript_required') ?></p></noscript>
    <div class="track-browser-layout">
        <div class="track-list-scroll" data-track-list tabindex="0" role="list" aria-label="<?= $view->text('tracks.title') ?>"></div>
        <section class="panel track-browser-map-panel" data-track-map-panel hidden>
            <h2 data-track-title></h2>
            <div id="track-browser-map" aria-label="<?= $view->text('map.title') ?>"></div>
            <button class="map-resize-handle" type="button" data-map-resize-for="track-browser-map" role="separator" aria-orientation="horizontal" aria-controls="track-browser-map" aria-label="<?= $view->escape($view->text('client.map_resize_handle')) ?>" title="<?= $view->escape($view->text('client.map_resize_handle')) ?>"><span class="map-resize-grip" aria-hidden="true"></span></button>
            <p data-track-map-info role="status"></p>
            <div class="track-edit-actions"<?= ($data['can_manage'] ?? false) ? '' : ' hidden' ?>>
                <button class="button secondary" type="button" data-track-merge disabled><?= $view->text('client.track_merge_previous') ?></button>
                <button class="button danger" type="button" data-track-delete disabled><?= $view->text('tracking.delete_track') ?></button>
            </div>
            <p data-track-protected hidden><?= $view->text('client.track_delete_protected') ?></p>
        </section>
    </div>
    <dialog class="track-calendar" data-track-calendar aria-labelledby="track-calendar-title">
        <div class="track-day-controls track-calendar-header">
            <button class="button secondary" type="button" data-track-month-next disabled aria-label="<?= $view->text('client.track_next_month') ?>">‹</button>
            <h2 id="track-calendar-title" class="track-calendar-title" data-track-month></h2>
            <button class="button secondary" type="button" data-track-month-previous disabled aria-label="<?= $view->text('client.track_previous_month') ?>">›</button>
        </div>
        <div class="track-calendar-weekdays" aria-hidden="true">
            <span><?= $view->text('tracks.weekday_mon') ?></span>
            <span><?= $view->text('tracks.weekday_tue') ?></span>
            <span><?= $view->text('tracks.weekday_wed') ?></span>
            <span><?= $view->text('tracks.weekday_thu') ?></span>
            <span><?= $view->text('tracks.weekday_fri') ?></span>
            <span><?= $view->text('tracks.weekday_sat') ?></span>
            <span><?= $view->text('tracks.weekday_sun') ?></span>
        </div>
        <div class="track-calendar-days" data-track-calendar-days></div>
        <div class="track-calendar-footer">
            <button class="button secondary" type="button" data-track-calendar-close><?= $view->text('common.cancel') ?></button>
            <button class="button secondary" type="button" data-track-calendar-latest disabled><?= $view->text('tracks.latest_day') ?></button>
        </div>
    </dialog>
</section>
<script src="assets/vendor/leaflet/leaflet.js" defer></script>
<script src="assets/map-view.js?v=2" defer></script>
<script src="assets/track-browser.js?v=5" defer></script>
