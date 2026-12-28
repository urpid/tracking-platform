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
?>
    <?php if ($data['tracks'] === []): ?><p><?= $view->text('tracking.no_tracks_available_yet') ?></p><?php else: ?>
    <ul class="record-list">
        <?php foreach ($data['tracks'] as $track): ?><li><a href="<?= $view->escape($view->route($view->locale === 'en' ? 'en/devices/' . $device->publicId . '/tracks/' . $track->publicId : 'de/geraete/' . $device->publicId . '/tracks/' . $track->publicId)) ?>"><strong><?= $view->localTime($track->startAt, 'minute', $view->text('activities.unknown')) ?></strong> – <?= $view->escape(match ($track->status) { 'provisional' => $view->text('tracking.provisional'), 'confirmed' => $view->text('tracking.confirmed'), 'superseded' => $view->text('tracking.superseded'), 'invalid' => $view->text('tracking.invalid'), default => $view->text('devices.unknown_status') }) ?></a></li><?php endforeach; ?>
    </ul>
    <nav class="pagination" aria-label="<?= $view->text('tracking.track_pages') ?>">
        <?php if ($data['offset'] > 0): ?><a class="button secondary" href="<?= $view->escape($view->route($data['page_action'], ['offset' => max(0, $data['offset'] - 100)])) ?>"><?= $view->text('activities.previous') ?></a><?php endif; ?>
        <?php if ($data['has_more']): ?><a class="button secondary" href="<?= $view->escape($view->route($data['page_action'], ['offset' => $data['offset'] + 100])) ?>"><?= $view->text('activities.next') ?></a><?php endif; ?>
    </nav>
    <?php endif; ?>
