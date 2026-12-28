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
/** @var array{csrf: string, upload_action: string, status_action: string, releases: list<\TrackingPlatform\Firmware\FirmwareCatalogRecord>} $data */
?>
<section class="page-intro">
    <h1><?= $view->text('firmware.firmware_catalog') ?></h1>
    <p><?= $view->text('firmware.gtfw_packages_are_fully_verified_before_storage_only_published_compatible') ?></p>
</section>
<section class="panel">
    <h2><?= $view->text('firmware.upload_package') ?></h2>
    <form method="post" enctype="multipart/form-data" action="<?= $view->escape($data['upload_action']) ?>">
        <input type="hidden" name="csrf_token" value="<?= $view->escape($data['csrf']) ?>">
        <label for="package"><?= $view->text('firmware.gtfw_file') ?></label>
        <input id="package" name="package" type="file" accept=".gtfw" required>
        <label for="build_reference"><?= $view->text('firmware.build_reference_optional') ?></label>
        <input id="build_reference" name="build_reference">
        <label for="release_notes"><?= $view->text('firmware.release_notes_optional') ?></label>
        <textarea id="release_notes" name="release_notes"></textarea>
        <button class="button" type="submit"><?= $view->text('firmware.save_as_draft') ?></button>
    </form>
</section>
<section class="panel">
    <h2><?= $view->text('firmware.releases') ?></h2>
    <?php if ($data['releases'] === []): ?>
        <p><?= $view->text('firmware.no_firmware_releases_yet') ?></p>
    <?php else: ?>
        <div class="table-scroll"><table>
            <thead><tr><th><?= $view->text('devices.version') ?></th><th><?= $view->text('firmware.board') ?></th><th><?= $view->text('firmware.file') ?></th><th><?= $view->text('activities.status') ?></th><th><?= $view->text('firmware.actions') ?></th></tr></thead>
            <tbody>
            <?php foreach ($data['releases'] as $release): ?>
                <tr>
                    <td><?= $view->escape($release->version) ?></td>
                    <td><?= $view->escape($release->boardTarget . ($release->boardRevision === '' ? '' : ' · ' . $release->boardRevision)) ?></td>
                    <td><?= $view->escape($release->originalFilename) ?><br><small><?= $view->escape((string) $release->packageSizeBytes) ?> bytes</small></td>
                    <td><?= $view->escape(match ($release->status) { 'draft' => $view->text('firmware.draft'), 'published' => $view->text('firmware.published'), 'withdrawn' => $view->text('firmware.withdrawn'), default => $release->status }) ?></td>
                    <td>
                        <?php if ($release->status !== 'published'): ?><form method="post" action="<?= $view->escape($data['status_action']) ?>" class="inline-form"><input type="hidden" name="csrf_token" value="<?= $view->escape($data['csrf']) ?>"><input type="hidden" name="release_public_id" value="<?= $view->escape($release->publicId) ?>"><input type="hidden" name="status" value="published"><button class="button secondary" type="submit"><?= $view->text('firmware.publish') ?></button></form><?php endif; ?>
                        <?php if ($release->status === 'published'): ?><form method="post" action="<?= $view->escape($data['status_action']) ?>" class="inline-form"><input type="hidden" name="csrf_token" value="<?= $view->escape($data['csrf']) ?>"><input type="hidden" name="release_public_id" value="<?= $view->escape($release->publicId) ?>"><input type="hidden" name="status" value="withdrawn"><button class="button danger" type="submit"><?= $view->text('firmware.withdraw') ?></button></form><?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
    <?php endif; ?>
</section>
