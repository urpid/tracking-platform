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
$groups = [
    'energy' => ['label' => $view->text('tracking.energy'), 'enabled' => false, 'readings' => []],
    'gnss' => ['label' => $view->text('tracking.gnss_and_position'), 'enabled' => false, 'readings' => []],
    'network' => ['label' => $view->text('tracking.mobile_and_network'), 'enabled' => false, 'readings' => []],
    'other' => ['label' => $view->text('tracking.other_readings'), 'enabled' => false, 'readings' => []],
];
foreach ($data['modules'] as $module) {
    if (!$module['enabled']) {
        continue;
    }
    $group = array_key_exists($module['metadata']['group'], $groups) ? $module['metadata']['group'] : 'other';
    $groups[$group]['enabled'] = true;
}
foreach ($data['readings'] as $reading) {
    if (!$reading->parsed->isValid()) {
        continue;
    }
    $group = array_key_exists($reading->metadata['group'], $groups) ? $reading->metadata['group'] : 'other';
    $groups[$group]['enabled'] = true;
    $groups[$group]['readings'][] = $reading;
}
$position = $data['position'];
$liveRefresh = $data['live_refresh'] ?? true;
$hasEnabledGroup = array_filter($groups, static fn(array $group): bool => $group['enabled']) !== [];
?>
<section class="panel"<?= $hasEnabledGroup ? '' : ' hidden' ?><?= $liveRefresh ? ' data-telemetry-live' : '' ?> data-device-id="<?= $view->escape($data['device']->publicId) ?>"<?php if ($liveRefresh): ?> data-refresh-endpoint="<?= $view->escape($data['telemetry_endpoint']) ?>"<?php endif; ?>>
    <h2><?= $view->text('tracking.known_telemetry') ?></h2>
    <?php if ($liveRefresh): ?><p data-live-error hidden><?= $view->text('devices.the_refresh_failed_the_last_display_is_kept') ?></p><?php endif; ?>
    <?php foreach ($groups as $key => $group):
        $hasPosition = $group['enabled'] && $key === 'gnss' && $position !== null;
        ?>
        <section class="telemetry-group" data-telemetry-group="<?= $view->escape($key) ?>" data-telemetry-enabled="<?= $group['enabled'] ? 'true' : 'false' ?>"<?= $group['enabled'] ? '' : ' hidden' ?>>
            <h3><?= $view->escape($group['label']) ?></h3>
            <p class="field-note" data-telemetry-group-empty<?= $group['readings'] === [] && !$hasPosition ? '' : ' hidden' ?>><?= $view->text('tracking.no_valid_enabled_readings_available_yet') ?></p>
            <dl class="telemetry-list" data-telemetry-group-values<?= $group['readings'] === [] ? ' hidden' : '' ?>>
                <?php foreach ($group['readings'] as $reading):
                    $value = $reading->parsed->value;
                    $decimals = $reading->metadata['decimals'];
                    $formatted = is_bool($value)
                        ? ($value ? $view->text('common.yes') : $view->text('common.no'))
                        : ((is_int($value) || is_float($value)) && is_int($decimals)
                            ? number_format((float) $value, $decimals, $view->locale === 'de' ? ',' : '.', '')
                            : (string) $value);
                    ?>
                    <div><dt><?= $view->escape($reading->metadata['label']) ?></dt><dd><?= $view->escape($formatted) ?><?= ($reading->metadata['unit'] ?? '') !== '' ? ' ' . $view->escape((string) $reading->metadata['unit']) : '' ?></dd><small data-telemetry-reading-description><?= $view->escape($reading->metadata['description']) ?></small><small class="telemetry-time" data-telemetry-reading-time><?= $reading->measuredAt !== null ? $view->localTime($reading->measuredAt) : $view->text('client.received_at') . $view->localTime($reading->receivedAt) ?></small></div>
                <?php endforeach; ?>
            </dl>
            <?php if ($key === 'gnss'): ?>
                <dl class="telemetry-list" data-telemetry-position<?= $position === null ? ' hidden' : '' ?>>
                    <div><dt><?= $view->text('tracking.last_valid_position') ?></dt><dd data-telemetry-position-coordinates><?= $position === null ? '' : $view->escape((string) $position['latitude'] . ', ' . (string) $position['longitude']) ?></dd><small data-telemetry-position-time><?= $view->localTime($position['measured_at'] ?? null) ?></small></div>
                </dl>
            <?php endif; ?>
        </section>
    <?php endforeach; ?>
</section>
<?php if ($liveRefresh): ?>
<script src="assets/live-refresh.js?v=3" defer></script>
<script src="assets/telemetry.js?v=4" defer></script>
<?php endif; ?>
