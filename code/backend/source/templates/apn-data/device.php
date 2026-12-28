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
/** @var array{device: \TrackingPlatform\Devices\DeviceRecord, snapshot: array{state: \TrackingPlatform\ApnData\ApnDataDescriptor|null, releases: list<\TrackingPlatform\ApnData\ApnDataRelease>, assignments: list<\TrackingPlatform\ApnData\ApnDataAssignment>, removal: array{status:string, error:?string}|null, manage: bool}, csrf: string, action: string, removeAction: string, back: string} $data */
$state = $data['snapshot']['state'];
?>
<section class="page-intro"><h1><?= $view->text('apn_data.device_heading_prefix') . $view->escape($data['device']->name) ?></h1></section>
<nav class="device-detail-nav"><a class="button secondary" href="<?= $view->escape($data['back']) ?>"><?= $view->text('common.back') ?></a></nav>
<section class="panel"><h2><?= $view->text('apn_data.last_reported_data_state') ?></h2>
<?php if ($state === null): ?><p><?= $view->text('apn_data.the_device_has_not_reported_support_for_separate_apn_data_packages') ?></p><?php else: ?>
<dl><dt><?= $view->text('apn_data.source') ?></dt><dd><?= $state->source === 'embedded' ? $view->text('apn_data.embedded_in_firmware') : $view->text('apn_data.separate_data_package') ?></dd>
<dt>APN / Carrier</dt><dd><?= $view->escape((string) $state->apnVersion . ' / ' . (string) $state->carrierVersion) ?></dd>
<dt><?= $view->text('apn_data.provider_schema') ?></dt><dd><?= $view->escape((string) $state->providerSchema) ?></dd>
<dt><?= $view->text('apn_data.logic_hash') ?></dt><dd><?= $view->escape($state->logicSha256) ?></dd>
<dt><?= $view->text('apn_data.package_hash') ?></dt><dd><?= $view->escape($state->packageSha256 ?? '—') ?></dd></dl><?php endif; ?></section>
<?php if ($data['snapshot']['manage']): ?>
<section class="panel"><h2><?= $view->text('apn_data.assign_data_update') ?></h2>
<?php if ($data['snapshot']['releases'] === []): ?><p><?= $view->text('apn_data.no_published_package_matches_the_reported_logic_and_format') ?></p><?php else: ?>
<form method="post" action="<?= $view->escape($data['action']) ?>"><input type="hidden" name="csrf_token" value="<?= $view->escape($data['csrf']) ?>">
<label for="apn-release"><?= $view->text('apn_data.data_package') ?></label><select id="apn-release" name="release_public_id" required><?php foreach ($data['snapshot']['releases'] as $release): ?><option value="<?= $view->escape($release->publicId) ?>"><?= $view->escape($release->filename . ' · APN ' . $release->apnVersion . ' / Carrier ' . $release->carrierVersion) ?></option><?php endforeach; ?></select>
<label for="apn-policy"><?= $view->text('apn_data.transfer') ?></label><select id="apn-policy" name="update_policy"><option value="wifi_only"><?= $view->text('apn_data.wi_fi_only') ?></option><option value="any_network"><?= $view->text('apn_data.wi_fi_or_cellular') ?></option></select>
<p><?= $view->text('apn_data.applying_the_package_restarts_the_tracker_an_existing_open_command_must_complete') ?></p><button class="button" type="submit"><?= $view->text('apn_data.assign_update') ?></button></form><?php endif; ?></section><?php endif; ?>
<?php if ($state !== null && $data['snapshot']['manage']): ?>
<form class="panel" method="post" action="<?= $view->escape($data['removeAction']) ?>">
    <input type="hidden" name="csrf_token" value="<?= $view->escape($data['csrf']) ?>">
    <p><?= $view->text('apn_data.remove_help') ?></p>
    <button class="button danger" type="submit"><?= $view->text('apn_data.remove') ?></button>
</form>
<?php endif; ?>
<?php if (($removal = $data['snapshot']['removal']) !== null): ?>
<p><?= $view->text('apn_data.last_removal') ?> <?= $view->escape(match ($removal['status']) {
    'pending', 'created' => $view->text('devices.command_created'), 'delivered' => $view->text('apn_data.delivered'),
    'successful' => $view->text('devices.successful'), 'failed' => $view->text('devices.failed'), default => $removal['status'],
}) ?> <?= $view->escape($removal['error'] ?? '') ?></p>
<?php endif; ?>
<section class="panel"><h2><?= $view->text('apn_data.assignments') ?></h2><?php if ($data['snapshot']['assignments'] === []): ?><p><?= $view->text('apn_data.no_data_updates_assigned_yet') ?></p><?php else: ?>
<div class="table-scroll"><table><thead><tr><th><?= $view->text('apn_data.created') ?></th><th><?= $view->text('activities.status') ?></th><th><?= $view->text('apn_data.transfer') ?></th><th><?= $view->text('apn_data.error_code') ?></th></tr></thead><tbody><?php foreach ($data['snapshot']['assignments'] as $assignment): ?><tr><td><?= $view->localTime($assignment->createdAt) ?></td><td><?= $view->escape(match ($assignment->status) { 'command_created' => $view->text('devices.command_created'), 'delivered' => $view->text('apn_data.delivered'), 'downloading' => $view->text('apn_data.download_started'), 'successful' => $view->text('devices.successful'), 'failed' => $view->text('devices.failed'), default => $assignment->status }) ?></td><td><?= $assignment->policy === 'wifi_only' ? $view->text('apn_data.wi_fi_only') : $view->text('apn_data.wi_fi_or_cellular') ?></td><td><?= $view->escape($assignment->failureCode ?? '—') ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?></section>
