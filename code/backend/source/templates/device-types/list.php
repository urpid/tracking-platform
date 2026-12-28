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
/** @var array{device_types: list<array{device_type: \TrackingPlatform\DeviceTypes\DeviceTypeRecord, owner_email: string}>, new_action: string} $data */
?>
<section class="page-intro">
    <p class="eyebrow">Tracking Platform</p>
    <h1><?= $view->text('device_types.title') ?></h1>
    <p><?= $view->text('device_types.device_types_belong_to_an_owner_account_and_can_then') ?></p>
    <a class="button secondary" href="<?= $view->escape($data['new_action']) ?>"><?= $view->text('device_types.create_device_type') ?></a>
</section>
<?php if ($data['device_types'] === []): ?>
    <section class="panel"><p><?= $view->text('device_types.no_device_types_yet') ?></p></section>
<?php else: ?>
    <section class="card-grid" aria-label="<?= $view->text('device_types.title') ?>">
        <?php foreach ($data['device_types'] as $entry): $deviceType = $entry['device_type']; ?>
            <article class="panel">
                <p class="eyebrow"><?= $view->escape($entry['owner_email']) ?></p>
                <h2><?= $view->escape($deviceType->name) ?></h2>
                <?php if ($deviceType->description !== null): ?><p><?= $view->escape($deviceType->description) ?></p><?php endif; ?>
                <a class="button secondary" href="<?= $view->escape($view->route(($view->locale === 'en' ? 'en/device-types/' : 'de/geraetetypen/') . $deviceType->publicId . '/' . ($view->locale === 'en' ? 'edit' : 'bearbeiten'))) ?>"><?= $view->text('device_types.edit') ?></a>
            </article>
        <?php endforeach; ?>
    </section>
<?php endif; ?>
