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
?>
<section class="page-intro">
    <h1><?= $view->text('sharing.public_device_position') ?></h1>
    <p><?= $view->text('sharing.only_the_last_valid_position_is_shown') ?></p>
</section>
<section class="panel" data-public-share data-refresh-endpoint="index.php?route=api/v1/public/share-position">
    <p data-share-status><?= $view->text('sharing.loading_position') ?></p>
    <p data-live-error hidden><?= $view->text('sharing.the_position_is_currently_unavailable') ?></p>
    <dl data-share-position hidden><dt><?= $view->text('sharing.latitude') ?></dt><dd data-share-latitude></dd><dt><?= $view->text('sharing.longitude') ?></dt><dd data-share-longitude></dd><dt><?= $view->text('sharing.measured_at') ?></dt><dd data-share-measured-at></dd></dl>
    <p class="error-hint" data-share-tile-error aria-live="polite" hidden><?= $view->text('sharing.map_tiles_could_not_be_loaded_position_data_remains_available') ?></p>
    <link rel="stylesheet" href="assets/vendor/leaflet/leaflet.css">
    <div id="public-share-map" class="map-canvas" aria-label="<?= $view->text('map.title') ?>"><p><?= $view->text('sharing.loading_position') ?></p></div>
    <button class="map-resize-handle" type="button" data-map-resize-for="public-share-map" role="separator" aria-orientation="horizontal" aria-controls="public-share-map" aria-label="<?= $view->escape($view->text('client.map_resize_handle')) ?>" title="<?= $view->escape($view->text('client.map_resize_handle')) ?>"><span class="map-resize-grip" aria-hidden="true"></span></button>
</section>
<script src="assets/live-refresh.js?v=3" defer></script>
<script src="assets/vendor/leaflet/leaflet.js" defer></script>
<script src="assets/map-view.js?v=2" defer></script>
<script src="assets/sharing.js?v=4" defer></script>
