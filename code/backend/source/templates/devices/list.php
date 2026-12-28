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
/** @var array{devices: list<array{device: \TrackingPlatform\Devices\DeviceRecord, status: string, manage: bool, overview: array{voltage: float|null, voltage_display: string|null, position: array{latitude: float, longitude: float, measured_at: string}|null, warnings: list<array{level: string, key: string, label: string}>, warning_rank: int, warning_count: int}}>, csrf: string, new_action: string, refresh_action: string} $data */
?>
<section class="device-overview" data-device-overview data-status-online="<?= $view->text('devices.online') ?>" data-status-inaktiv="<?= $view->text('devices.inactive') ?>" data-status-offline="<?= $view->text('devices.offline') ?>" data-owner-label="<?= $view->escape($view->text('client.owner')) ?>" data-device-type-label="<?= $view->escape($view->text('client.device_type')) ?>" data-refresh-endpoint="<?= $view->escape($data['refresh_action']) ?>" data-device-detail-prefix="<?= $view->escape($view->locale === 'en' ? 'en/devices/' : 'de/geraete/') ?>" data-details-label="<?= $view->escape($view->text('client.details')) ?>" data-position-label="<?= $view->escape($view->text('client.last_position')) ?>" data-no-position="<?= $view->escape($view->text('client.no_position')) ?>" data-no-contact="<?= $view->escape($view->text('devices.no_contact_yet')) ?>" data-warnings-label="<?= $view->escape($view->text('devices.view_warnings')) ?>">
    <section class="page-intro">
        <p class="eyebrow">Tracking Platform</p>
        <h1><?= $view->text('devices.title') ?></h1>
        <p><?= $view->text('devices.overview_of_the_devices_you_can_access') ?></p>
        <a class="button secondary" href="<?= $view->escape($data['new_action']) ?>"><?= $view->text('devices.create_device') ?></a>
    </section>
    <p class="field-note" data-live-error hidden><?= $view->text('devices.the_refresh_failed_the_last_display_is_kept') ?></p>
        <section class="panel" data-device-empty<?= $data['devices'] === [] ? '' : ' hidden' ?>><p><?= $view->text('devices.no_devices_yet') ?></p></section>
        <section class="card-grid" data-device-cards aria-label="<?= $view->text('devices.title') ?>">
            <?php foreach ($data['devices'] as $entry): $device = $entry['device']; $overview = $entry['overview']; ?>
                <article class="panel device-card" data-device-id="<?= $view->escape($device->publicId) ?>">
                    <p class="eyebrow" data-device-status><?= $view->escape(match ($entry['status']) { 'online' => $view->text('devices.online'), 'inaktiv' => $view->text('devices.inactive'), 'offline' => $view->text('devices.offline'), default => $entry['status'] }) ?></p>
                    <h2 data-device-name><?= $view->escape($device->name) ?></h2>
                    <?php if ($device->ownerEmail !== null): ?><p data-device-owner><?= $view->text('client.owner') . $view->escape($device->ownerEmail) ?></p><?php endif; ?>
                    <?php if ($device->deviceTypeName !== null): ?><p data-device-type><?= $view->text('client.device_type') . $view->escape($device->deviceTypeName) ?></p><?php endif; ?>
                    <p data-device-last-contact data-no-contact="<?= $view->escape($view->text('devices.no_contact_yet')) ?>"><?= $view->localTime($device->lastContactAt, 'millisecond', $view->text('devices.no_contact_yet')) ?></p>
                    <?php if (($overview['voltage_display'] ?? null) !== null): ?><p data-device-voltage><?= $view->escape($overview['voltage_display']) ?></p><?php endif; ?>
                    <?php if ($overview['position'] !== null): ?><p data-device-position><?= $view->text('client.last_position') . $view->escape((string) $overview['position']['latitude']) . ', ' . $view->escape((string) $overview['position']['longitude']) . ' · ' . $view->localTime($overview['position']['measured_at']) ?></p><?php else: ?><p data-device-position><?= $view->text('client.no_position') ?></p><?php endif; ?>
                    <a data-device-warning<?= $overview['warnings'] === [] ? ' hidden' : '' ?> href="<?= $view->escape($view->route($view->locale === 'en' ? 'en/devices/' . $device->publicId : 'de/geraete/' . $device->publicId)) ?>#device-warnings" aria-label="<?= $view->text('devices.view_warnings') ?>" title="<?= $view->text('devices.view_warnings') ?>"><span aria-hidden="true">⚠</span></a>
                    <a class="button secondary" data-device-details href="<?= $view->escape($view->route($view->locale === 'en' ? 'en/devices/' . $device->publicId : 'de/geraete/' . $device->publicId)) ?>"><?= $view->text('client.details') ?></a>
                </article>
            <?php endforeach; ?>
        </section>
</section>
<script src="assets/live-refresh.js?v=3" defer></script>
<script src="assets/devices.js?v=5" defer></script>
