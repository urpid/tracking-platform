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
<h2><?= $view->text('devices.update_assignments') ?></h2>
<?php if ($data['snapshot']['assignments'] === []): ?>
    <p><?= $view->text('devices.no_update_assignments_yet') ?></p>
<?php else: ?>
    <div class="table-scroll"><table><thead><tr><th><?= $view->text('devices.version') ?></th><th><?= $view->text('activities.status') ?></th><th><?= $view->text('devices.policy') ?></th><th><?= $view->text('activities.created') ?></th></tr></thead><tbody>
    <?php foreach ($data['snapshot']['assignments'] as $assignment): $assignmentStatus = match ((string) ($assignment['status'] ?? '')) {
        'pending' => $view->text('devices.pending'), 'command_created' => $view->text('devices.command_created'), 'delivered' => $view->text('devices.delivered'), 'downloading' => $view->text('devices.downloading'), 'installing' => $view->text('devices.installing'), 'successful' => $view->text('devices.successful'), 'failed' => $view->text('devices.failed'), 'rolled_back' => $view->text('devices.rolled_back'), 'cancelled' => $view->text('devices.cancelled'), default => $view->text('devices.unknown_status')
    };
        $assignmentPolicy = ($assignment['update_policy'] ?? '') === 'wifi_only' ? $view->text('devices.known_wi_fi_only') : $view->text('devices.current_network'); ?><tr><td><?= $view->escape((string) ($assignment['version'] ?? '')) ?></td><td><?= $view->escape($assignmentStatus) ?><?php if (($assignment['failure_code'] ?? null) === 'icu_data_incompatible'): ?><br><?= $view->text('errors.icu_data_incompatible') ?><?php endif; ?></td><td><?= $view->escape($assignmentPolicy) ?></td><td><?= $view->localTime($assignment['created_at'] ?? null) ?></td></tr><?php endforeach; ?>
    </tbody></table></div>
<?php endif; ?>
