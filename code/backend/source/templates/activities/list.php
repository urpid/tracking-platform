<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    $scriptFilename = $_SERVER['SCRIPT_FILENAME'] ?? null;
    if (is_string($scriptFilename) && realpath($scriptFilename) === realpath(__FILE__)) {
        http_response_code(404);
        exit;
    }
}

use TrackingPlatform\Activities\ActivityStatus;

/** @var \TrackingPlatform\Shared\View\View $view */
/** @var array<string, mixed> $data */
$device = $data['device'];
$trackingBase = ($view->locale === 'en' ? 'en/devices/' : 'de/geraete/') . $device->publicId;
?>
<section class="page-intro"><p class="eyebrow"><?= $view->text('activities.title') ?></p><h1><?= $view->escape($device->name) ?></h1></section>
<nav class="device-detail-nav" aria-label="<?= $view->text('activities.device_sections') ?>">
    <a class="button secondary" href="<?= $view->escape($view->route($trackingBase)) ?>"><?= $view->text('common.back') ?></a>
</nav>
<section class="panel">
    <?php if ($data['activities'] === []): ?><p><?= $view->text('activities.no_activities_available_yet') ?></p><?php else: ?>
    <ul class="record-list">
        <?php foreach ($data['activities'] as $activity): ?><li><a href="<?= $view->escape($view->route($view->locale === 'en' ? 'en/devices/' . $device->publicId . '/activities/' . $activity->publicId : 'de/geraete/' . $device->publicId . '/aktivitaeten/' . $activity->publicId)) ?>"><strong><?= $view->escape($activity->activityType) ?></strong> — <?= $view->escape(ActivityStatus::label($activity->status, $view->locale)) ?> · <?= $view->localTime($activity->startedAt, 'minute', $view->text('activities.unknown')) ?></a></li><?php endforeach; ?>
    </ul>
    <nav class="pagination" aria-label="<?= $view->text('activities.activity_pages') ?>">
        <?php if ($data['offset'] > 0): ?><a class="button secondary" href="<?= $view->escape($view->route($data['page_action'], ['offset' => max(0, $data['offset'] - 100)])) ?>"><?= $view->text('activities.previous') ?></a><?php endif; ?>
        <?php if ($data['has_more']): ?><a class="button secondary" href="<?= $view->escape($view->route($data['page_action'], ['offset' => $data['offset'] + 100])) ?>"><?= $view->text('activities.next') ?></a><?php endif; ?>
    </nav>
    <?php endif; ?>
</section>
