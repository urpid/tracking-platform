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
$trackNavigation = ($data['track_navigation'] ?? false) === true;
?>
<link rel="stylesheet" href="assets/vendor/leaflet/leaflet.css">
<section class="panel map-panel" data-external-refresh="<?= ($data['external_refresh'] ?? false) ? 'true' : 'false' ?>" data-device-id="<?= $view->escape($device->publicId) ?>" data-position-endpoint="<?= $view->escape($view->route('api/v1/web/devices/' . $device->publicId . '/position')) ?>" data-history-endpoint="<?= $view->escape($view->route('api/v1/web/devices/' . $device->publicId . '/history')) ?>" data-tracks-endpoint="<?= $view->escape($view->route('api/v1/web/devices/' . $device->publicId . '/tracks')) ?>" data-boundary-start-label="<?= $view->escape($view->text('client.track_start')) ?>" data-boundary-end-label="<?= $view->escape($view->text('client.track_end')) ?>" data-timezone-notice="<?= $view->escape($view->text('tracking.the_time_zone_was_missing_or_invalid_utc_was_used')) ?>" data-status-online="<?= $view->escape($view->text('devices.online')) ?>" data-status-inactive="<?= $view->escape($view->text('devices.inactive')) ?>" data-status-offline="<?= $view->escape($view->text('devices.offline')) ?>" data-pending-state-pending="<?= $view->text('devices.pending') ?>" data-pending-state-running="<?= $view->text('tracking.processing') ?>" data-pending-state-failed="<?= $view->text('devices.failed') ?>" data-pending-label="<?= $view->escape($view->text('client.track_processing')) ?>">
    <p class="map-status" data-map-status aria-live="polite"></p>
    <p class="map-pending" data-map-pending aria-live="polite"<?= ($data['pending'] ?? null) === null ? ' hidden' : '' ?>><?php if (($data['pending'] ?? null) !== null): ?><?= $view->text('tracking.track_processing') . $view->escape(match ($data['pending']->state) {
        'pending' => $view->text('devices.pending'), 'running' => $view->text('tracking.processing'), 'failed' => $view->text('devices.failed'), default => $view->text('devices.unknown_status')
    }) ?><?php endif; ?></p>
    <p class="notice" data-map-timezone-notice aria-live="polite" hidden></p>
    <div class="map-frame">
        <div id="tracking-map" class="map-canvas" aria-label="<?= $view->text('map.title') ?>"></div>
        <div class="map-messages" role="region" aria-label="<?= $view->text('tracking.map_messages') ?>" tabindex="0">
            <p data-map-position-empty role="status"><?= $view->text('client.no_position_yet') ?></p>
            <p class="error-hint" data-map-error aria-live="polite" hidden><?= $view->text('tracking.refresh_temporarily_unavailable_the_last_state_remains_visible') ?></p>
            <p class="error-hint" data-map-tile-error aria-live="polite" hidden><?= $view->text('sharing.map_tiles_could_not_be_loaded_position_data_remains_available') ?></p>
            <p class="error-hint" data-map-limit-error hidden><?= $view->text('tracking.the_selected_period_contains_too_many_positions_please_narrow_the') ?></p>
            <p data-map-history-empty role="status" hidden><?= $view->text('tracking.no_valid_positions_in_the_selected_period') ?></p>
            <p data-map-track-empty role="status" hidden><?= $view->text('tracking.no_track_available_yet') ?></p>
            <?php if ($trackNavigation): ?><p data-map-track-range-empty role="status" hidden><?= $view->text('tracking.this_track_does_not_yet_have_a_complete_time_range') ?></p><?php endif; ?>
            <?php if ($trackNavigation): ?><p data-map-track-navigation-empty data-newer="<?= $view->text('tracking.no_newer_track_available') ?>" data-older="<?= $view->text('tracking.no_older_track_available') ?>" role="status" hidden></p><?php endif; ?>
        </div>
    </div>
    <button class="map-resize-handle" type="button" data-map-resize-for="tracking-map" role="separator" aria-orientation="horizontal" aria-controls="tracking-map" aria-label="<?= $view->escape($view->text('client.map_resize_handle')) ?>" title="<?= $view->escape($view->text('client.map_resize_handle')) ?>"><span class="map-resize-grip" aria-hidden="true"></span></button>
    <p data-map-position-info data-empty="<?= $view->escape($view->text('client.no_position_yet')) ?>" aria-live="polite" hidden><?= $view->text('client.no_position_yet') ?></p>
    <form class="history-controls" data-history-form>
        <?php if ($trackNavigation): ?>
        <div class="track-navigation" role="group" aria-label="<?= $view->text('tracking.track_navigation') ?>" data-track-navigation-endpoint="<?= $view->escape($view->route('api/v1/web/devices/' . $device->publicId . '/track-neighbor')) ?>">
            <button class="button secondary" type="button" data-history-track-newer aria-label="<?= $view->text('tracking.newer_track') ?>" title="<?= $view->text('tracking.newer_track') ?>">&lt;&lt;</button>
            <button class="button secondary" type="button" data-history-last-track aria-label="<?= $view->text('tracking.last_track') ?>" title="<?= $view->text('tracking.last_track') ?>"><span aria-hidden="true">⌂</span></button>
            <button class="button secondary" type="button" data-history-track-older aria-label="<?= $view->text('tracking.older_track') ?>" title="<?= $view->text('tracking.older_track') ?>">&gt;&gt;</button>
        </div>
        <?php else: ?>
        <button class="button secondary" type="button" data-history-last-track><?= $view->text('tracking.last_track') ?></button>
        <?php endif; ?>
        <button class="button secondary" type="button" data-history-today><?= $view->text('tracking.today') ?></button>
        <label class="checkbox-row button danger"><input type="checkbox" data-follow-mode checked> <?= $view->text('tracking.follow_position') ?></label>
        <label><?= $view->text('tracking.from') ?><input type="datetime-local" name="from" step="0.001"></label>
        <label><?= $view->text('tracking.to') ?><input type="datetime-local" name="to" step="0.001"></label>
        <button class="button" type="submit"><?= $view->text('tracking.load_history') ?></button>
    </form>
</section>
<script src="assets/vendor/leaflet/leaflet.js" defer></script>
<script src="assets/map-view.js?v=2" defer></script>
<script src="assets/tracking-map.js?v=10" defer></script>
