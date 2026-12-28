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
/** @var array{csrf: string, base: string, releases: list<\TrackingPlatform\ApnData\ApnDataRelease>} $data */
?>
<section class="page-intro"><h1><?= $view->text('apn_data.apn_data_packages') ?></h1><p><?= $view->text('apn_data.full_gtap_packages_update_apn_and_carrier_data_they_do_not_change') ?></p></section>
<section class="panel">
    <h2><?= $view->text('firmware.upload_package') ?></h2>
    <form method="post" enctype="multipart/form-data" action="<?= $view->escape($view->route($data['base'] . '/upload')) ?>">
        <input type="hidden" name="csrf_token" value="<?= $view->escape($data['csrf']) ?>">
        <label for="apn-package"><?= $view->text('apn_data.gtap_file') ?></label><input id="apn-package" name="package" type="file" accept=".gtap,.gtapn" required>
        <label for="apn-notes"><?= $view->text('firmware.release_notes_optional') ?></label><textarea id="apn-notes" name="release_notes"></textarea>
        <button class="button" type="submit"><?= $view->text('firmware.save_as_draft') ?></button>
    </form>
</section>
<section class="panel"><h2><?= $view->text('apn_data.packages') ?></h2>
<?php if ($data['releases'] === []): ?><p><?= $view->text('apn_data.no_apn_data_packages_yet') ?></p><?php else: ?>
<div class="table-scroll"><table><thead><tr><th><?= $view->text('firmware.file') ?></th><th><?= $view->text('apn_data.data_versions') ?></th><th><?= $view->text('apn_data.compatibility') ?></th><th><?= $view->text('activities.status') ?></th><th><?= $view->text('firmware.actions') ?></th></tr></thead><tbody>
<?php foreach ($data['releases'] as $release): ?>
<tr><td><?= $view->escape($release->filename) ?><br><small><?= $view->escape((string) $release->packageSize) ?> bytes</small><?php if ($release->notes !== null): ?><p><?= $view->escape($release->notes) ?></p><?php endif; ?></td>
<td>APN <?= $view->escape((string) $release->apnVersion) ?><br>Carrier <?= $view->escape((string) $release->carrierVersion) ?></td>
<td><?= $view->text('apn_data.schema_prefix') . $view->escape((string) $release->providerSchema) ?><br><small><?php foreach (str_split($release->logicSha256, 16) as $part): ?><?= $view->escape($part) ?><wbr><?php endforeach; ?></small></td>
<td><?= $view->escape(match ($release->status) { 'draft' => $view->text('apn_data.draft'), 'published' => $view->text('apn_data.published'), 'withdrawn' => $view->text('apn_data.withdrawn'), default => $release->status }) ?></td>
<td><form method="post" action="<?= $view->escape($view->route($data['base'] . '/status')) ?>"><input type="hidden" name="csrf_token" value="<?= $view->escape($data['csrf']) ?>"><input type="hidden" name="release_public_id" value="<?= $view->escape($release->publicId) ?>"><input type="hidden" name="status" value="<?= $release->status === 'published' ? 'withdrawn' : 'published' ?>"><button class="<?= $release->status === 'published' ? 'button danger' : 'button secondary' ?>" type="submit"><?= $release->status === 'published' ? $view->text('firmware.withdraw') : $view->text('firmware.publish') ?></button></form></td></tr>
<?php endforeach; ?></tbody></table></div><?php endif; ?></section>
