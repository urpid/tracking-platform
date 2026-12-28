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
?>
<section class="panel" id="update-history">
    <h2 tabindex="-1"><?= $view->text('system_update.history') ?></h2>
    <?php if ($data['history'] === []): ?>
        <p><?= $view->text('system_update.history_empty') ?></p>
    <?php else: ?>
        <div class="table-scroll"><table>
            <thead><tr>
                <th><?= $view->text('system_update.history_time') ?></th><th><?= $view->text('system_update.history_versions') ?></th>
                <th><?= $view->text('system_update.history_content') ?></th>
                <th><?= $view->text('system_update.history_sql') ?></th>
                <th><?= $view->text('system_update.history_code') ?></th>
                <th><?= $view->text('activities.status') ?></th>
            </tr></thead>
            <tbody>
            <?php foreach ($data['history'] as $entry): ?>
                <tr>
                    <td><?= $entry['status'] === 'complete' ? $view->localTime($entry['at'], 'short-minute') : '—' ?></td>
                    <td><?php if ($entry['from'] !== null || $entry['kind'] !== 'migration'): ?><?= $view->escape($entry['from'] ?? '') ?> → <?php endif; ?><?= $view->escape($entry['version']) ?></td>
                    <td><?= $view->text(sprintf('system_update.kind_%s', $entry['kind'] === 'migration' ? 'sql' : $entry['kind'])) ?></td>
                    <td><?= $entry['migration_count'] ?></td>
                    <td><?= $entry['code_changes'] === null ? '—' : $view->escape(implode('/', $entry['code_changes'])) ?></td>
                    <td><?= $view->text(sprintf('system_update.status_%s', $entry['status'])) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
    <?php endif; ?>
    <?php $number = $data['history_page'] ?? 1; ?>
    <?php if ($number > 1 || ($data['has_more'] ?? false)): ?>
        <?php $route = $view->locale === 'en' ? 'en/system/update' : 'de/system/aktualisierung'; ?>
        <nav class="pagination" aria-label="<?= $view->text('system_update.history') ?>">
            <?php if ($number > 1): ?><a class="button secondary" rel="prev" href="<?= $view->escape($view->route($route, ['history_page' => $number - 1, 'history_snapshot' => $data['history_snapshot']])) ?>#update-history"><?= $view->text('common.back') ?></a><?php endif; ?>
            <?php if ($data['has_more']): ?><a class="button secondary" rel="next" href="<?= $view->escape($view->route($route, ['history_page' => $number + 1, 'history_snapshot' => $data['history_snapshot']])) ?>#update-history"><?= $view->text('system_update.history_next') ?></a><?php endif; ?>
        </nav>
    <?php endif; ?>
</section>
