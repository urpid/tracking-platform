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
/** @var array{view: string, devices: list<\TrackingPlatform\Devices\DeviceRecord>, device_names: array<int, string>, grants: list<\TrackingPlatform\Sharing\GrantRecord>, links: list<\TrackingPlatform\Sharing\AnonymousLinkRecord>, csrf: string, management_route: string, grant_action: string, anonymous_action: string, link_revoke_actions: array<int, string>} $data */
$devices = $data['devices'];
$deviceNames = $data['device_names'];
$grants = $data['grants'];
$links = $data['links'];
$viewMode = $data['view'];
?>
<section class="page-intro">
    <h1><?= $view->text('sharing.shares') ?></h1>
    <p><?= $view->text('sharing.shares_overview') ?></p>
    <p><?= $view->text('sharing.only_the_account_owner_can_change_shares_operators_and_device') ?></p>
</section>
<nav class="sharing-view-switch" aria-label="<?= $view->text('sharing.shares') ?>">
    <a class="button secondary"<?= $viewMode === 'current' ? ' aria-current="page"' : '' ?> href="<?= $view->escape($view->route($data['management_route'])) ?>"><?= $view->text('sharing.current_shares') ?></a>
    <a class="button secondary"<?= $viewMode === 'add' ? ' aria-current="page"' : '' ?> href="<?= $view->escape($view->route($data['management_route'], ['view' => 'add'])) ?>"><?= $view->text('sharing.add_share') ?></a>
</nav>
<?php if ($viewMode === 'current'): ?>
<section class="panel">
    <h2><?= $view->text('sharing.current_shares') ?></h2>
    <?php if ($grants === [] && $links === []): ?>
        <p><?= $view->text('sharing.no_active_shares') ?></p>
    <?php else: ?>
        <div class="table-scroll"><table>
            <thead><tr><th><?= $view->text('sharing.device_or_account') ?></th><th><?= $view->text('sharing.email_or_prefix') ?></th><th><?= $view->text('sharing.permission') ?></th><th><?= $view->text('sharing.edit') ?></th><th><?= $view->text('firmware.actions') ?></th></tr></thead>
            <tbody>
            <?php foreach ($grants as $grant): ?>
                <tr>
                    <td><?= $grant->scopeKind === 'account' ? $view->text('auth.account') : $view->escape($deviceNames[$grant->deviceId] ?? '—') ?></td>
                    <td><?= $view->escape($grant->granteeEmail ?? '—') ?></td>
                    <td><?= $view->text($grant->permission === 'manage' ? 'sharing.manage' : 'sharing.read') ?></td>
                    <td>
                        <form method="post" action="<?= $view->escape($data['grant_action']) ?>" class="inline-form">
                            <input type="hidden" name="csrf_token" value="<?= $view->escape($data['csrf']) ?>">
                            <input type="hidden" name="action" value="edit">
                            <input type="hidden" name="grant_id" value="<?= $grant->id ?>">
                            <select name="permission" aria-label="<?= $view->text('sharing.permission') ?>"><option value="read"<?= $grant->permission === 'read' ? ' selected' : '' ?>><?= $view->text('sharing.read') ?></option><option value="manage"<?= $grant->permission === 'manage' ? ' selected' : '' ?>><?= $view->text('sharing.manage') ?></option></select>
                            <button class="button secondary" type="submit"><?= $view->text('sharing.edit') ?></button>
                        </form>
                    </td>
                    <td>
                        <form method="post" action="<?= $view->escape($data['grant_action']) ?>" class="inline-form">
                            <input type="hidden" name="csrf_token" value="<?= $view->escape($data['csrf']) ?>">
                            <input type="hidden" name="action" value="revoke">
                            <input type="hidden" name="grant_id" value="<?= $grant->id ?>">
                            <button class="button danger" type="submit"><?= $view->text('sharing.revoke') ?></button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
            <?php foreach ($links as $link): ?>
                <tr>
                    <td><?= $view->escape($deviceNames[$link->deviceId] ?? '—') ?></td>
                    <td><?= $view->escape($link->name) ?> (<?= $view->escape($link->tokenPrefix) ?>)</td>
                    <td><?= $view->text('sharing.read') ?></td>
                    <td></td>
                    <td>
                        <form method="post" action="<?= $view->escape($data['link_revoke_actions'][$link->id]) ?>" class="inline-form">
                            <input type="hidden" name="csrf_token" value="<?= $view->escape($data['csrf']) ?>">
                            <button class="button danger" type="submit"><?= $view->text('sharing.revoke') ?></button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
    <?php endif; ?>
</section>
<?php else: ?>
<section class="panel">
    <h2><?= $view->text('sharing.registered_users') ?></h2>
    <form method="post" action="<?= $view->escape($data['grant_action']) ?>">
        <input type="hidden" name="csrf_token" value="<?= $view->escape($data['csrf']) ?>">
        <input type="hidden" name="action" value="create">
        <label for="grantee_email"><?= $view->text('sharing.registered_recipient_email') ?></label>
        <input id="grantee_email" name="grantee_email" type="email" autocomplete="email" required>
        <label for="scope_kind"><?= $view->text('sharing.scope') ?></label>
        <select id="scope_kind" name="scope_kind">
            <option value="account"><?= $view->text('sharing.entire_account') ?></option>
            <?php foreach ($devices as $device): ?>
                <option value="<?= $view->escape($device->publicId) ?>"><?= $view->escape($device->name) ?></option>
            <?php endforeach; ?>
        </select>
        <label for="permission"><?= $view->text('sharing.permission') ?></label>
        <select id="permission" name="permission"><option value="read"><?= $view->text('sharing.read') ?></option><option value="manage"><?= $view->text('sharing.manage') ?></option></select>
        <button class="button" type="submit"><?= $view->text('sharing.grant_access') ?></button>
    </form>
</section>
<section class="panel">
    <h2><?= $view->text('sharing.anonymous_links') ?></h2>
    <?php if ($devices === []): ?>
        <p><?= $view->text('sharing.no_devices_for_links') ?></p>
    <?php else: ?>
        <form method="post" action="<?= $view->escape($data['anonymous_action']) ?>">
            <input type="hidden" name="csrf_token" value="<?= $view->escape($data['csrf']) ?>">
            <label for="link_device"><?= $view->text('devices.device') ?></label>
            <select id="link_device" name="device" required>
                <?php foreach ($devices as $device): ?>
                    <option value="<?= $view->escape($device->publicId) ?>"><?= $view->escape($device->name) ?></option>
                <?php endforeach; ?>
            </select>
            <label for="share_name"><?= $view->text('sharing.link_name') ?></label>
            <input id="share_name" name="name" required>
            <button class="button" type="submit"><?= $view->text('sharing.create_link') ?></button>
        </form>
    <?php endif; ?>
</section>
<?php endif; ?>
