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
$activity = $data['activity'];
?>
<section class="page-intro"><p class="eyebrow"><?= $view->text('activities.activity') ?></p><h1><?= $view->escape($device->name) ?></h1><p><?= $view->escape($activity->activityType) ?> · <?= $view->escape(ActivityStatus::label($activity->status, $view->locale)) ?></p></section>
<section class="panel">
    <dl class="data-list">
        <dt><?= $view->text('activities.status') ?></dt><dd><?= $view->escape(ActivityStatus::label($activity->status, $view->locale)) ?></dd>
        <dt><?= $view->text('activities.started') ?></dt><dd><?= $view->localTime($activity->startedAt, 'millisecond', $view->text('activities.unknown')) ?></dd>
        <dt><?= $view->text('activities.ended') ?></dt><dd><?= $view->localTime($activity->endedAt, 'millisecond', $view->text('activities.unknown')) ?></dd>
        <dt><?= $view->text('activities.created') ?></dt><dd><?= $view->localTime($activity->createdAt) ?></dd>
    </dl>
</section>
<section class="panel"><h2><?= $view->text('activities.positions') ?></h2>
    <?php if ($data['positions'] === []): ?><p><?= $view->text('activities.no_valid_positions_assigned') ?></p><?php else: ?>
    <ol class="record-list"><?php foreach ($data['positions'] as $position): ?><li><?= $view->localTime($position->measuredAt) ?> — <?= $view->escape((string) $position->latitude) ?>, <?= $view->escape((string) $position->longitude) ?></li><?php endforeach; ?></ol>
    <?php endif; ?>
    <?php if ($data['offset'] > 0 || $data['has_more']): ?><nav class="pagination" aria-label="<?= $view->text('activities.activity_position_pages') ?>"><?php if ($data['offset'] > 0): ?><a class="button secondary" href="<?= $view->escape($view->route($data['page_action'], ['offset' => max(0, $data['offset'] - 500)])) ?>"><?= $view->text('activities.previous') ?></a><?php endif; ?><?php if ($data['has_more']): ?><a class="button secondary" href="<?= $view->escape($view->route($data['page_action'], ['offset' => $data['offset'] + 500])) ?>"><?= $view->text('activities.next') ?></a><?php endif; ?></nav><?php endif; ?>
</section>
