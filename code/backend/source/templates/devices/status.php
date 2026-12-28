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
$overview = $data['overview'];
$statusClass = match ($data['status']) {
    'online' => 'online',
    'inaktiv' => 'inactive',
    default => 'offline',
};
$statusLabel = match ($data['status']) {
    'online' => $view->text('devices.online'),
    'inaktiv' => $view->text('devices.inactive'),
    'offline' => $view->text('devices.offline'),
    default => $data['status'],
};
?>
<section class="panel device-status-panel">
    <div class="device-status-head">
        <h1><?= $view->escape($device->name) ?></h1>
        <div class="device-status-badges">
            <span class="status-badge is-<?= $statusClass ?>"><?= $view->escape($statusLabel) ?></span>
            <?php if (($overview['voltage_display'] ?? null) !== null): ?><span class="status-badge is-neutral"><?= $view->escape($overview['voltage_display']) ?></span><?php endif; ?>
        </div>
    </div>
    <dl class="device-meta">
        <div><dt><?= $view->text('devices.last_contact') ?></dt><dd><?= $view->localTime($device->lastContactAt, 'millisecond', $view->text('devices.no_contact_yet')) ?></dd></div>
        <div><dt><?= $view->escape(rtrim($view->text('devices.last_valid_position_time'), ': ')) ?></dt><dd><?= $view->localTime($overview['position']['measured_at'] ?? null, 'millisecond', $view->text('client.no_position')) ?></dd></div>
        <?php if ($device->deviceTypeName !== null): ?><div><dt><?= $view->escape(rtrim($view->text('client.device_type'), ': ')) ?></dt><dd><?= $view->escape($device->deviceTypeName) ?></dd></div><?php endif; ?>
        <?php if ($device->ownerEmail !== null): ?><div class="device-meta-wide"><dt><?= $view->escape(rtrim($view->text('client.owner'), ': ')) ?></dt><dd><?= $view->escape($device->ownerEmail) ?></dd></div><?php endif; ?>
    </dl>
    <?php if ($device->lastBootReport !== null): ?>
        <details class="device-reboot-report">
            <summary><span class="device-reboot-label"><?= $view->escape(rtrim($view->text('devices.last_reboot_report'), ': ')) ?></span><?php if ($device->lastBootReportAt !== null): ?> <span class="device-reboot-time"><?= $view->localTime($device->lastBootReportAt, 'short-minute') ?></span><?php endif; ?> <code class="device-reboot-preview" title="<?= $view->escape($device->lastBootReport) ?>"><?= $view->escape($device->lastBootReport) ?></code></summary>
            <p class="device-reboot-full"><?php if ($device->lastBootReportAt !== null): ?><?= $view->localTime($device->lastBootReportAt) ?> · <?php endif; ?><code><?= $view->escape($device->lastBootReport) ?></code></p>
        </details>
    <?php endif; ?>
</section>
<?php if ($overview['warnings'] !== []): ?><section id="device-warnings" class="panel device-warnings" role="alert"><h2><?= $view->text('client.warnings') ?></h2><ul><?php foreach ($overview['warnings'] as $warning): ?><li data-warning-level="<?= $view->escape($warning['level']) ?>"><span aria-hidden="true">⚠</span> <?= $view->escape($warning['label']) ?></li><?php endforeach; ?></ul></section><?php endif; ?>
