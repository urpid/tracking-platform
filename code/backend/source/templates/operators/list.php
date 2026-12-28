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
/** @var array{users: list<\TrackingPlatform\Users\OperatorUserRecord>, csrf: string, role_action: string, suspend_action: string, unsuspend_action: string, delete_action: string} $data */
?>
<section class="page-intro">
    <h1><?= $view->text('common.user_administration') ?></h1>
    <p><?= $view->text('operators.manage_operator_roles_and_account_status') ?></p>
</section>
<section class="panel">
    <div class="table-scroll"><table class="table-stack-mobile">
        <thead><tr><th><?= $view->text('operators.email') ?></th><th><?= $view->text('activities.status') ?></th><th><?= $view->text('firmware.actions') ?></th></tr></thead>
        <tbody>
        <?php foreach ($data['users'] as $user): ?>
            <tr>
                <td><?= $view->escape($user->email) ?></td>
                <td><?= $view->escape(match ($user->status) { 'active' => $view->text('auth.active'), 'suspended' => $view->text('auth.suspended'), 'pending_verification' => $view->text('auth.verification_pending'), default => $user->status }) ?><?= $user->operator ? ' · ' . $view->text('operators.operator') : '' ?></td>
                <td><div class="table-actions">
                    <form method="post" action="<?= $view->escape($data['role_action']) ?>" class="inline-form"><input type="hidden" name="csrf_token" value="<?= $view->escape($data['csrf']) ?>"><input type="hidden" name="user_id" value="<?= $user->id ?>"><input type="hidden" name="action" value="<?= $user->operator ? 'revoke' : 'grant' ?>"><button class="<?= $user->operator ? 'button danger' : 'button secondary' ?>" type="submit"><?= $user->operator ? $view->text('operators.revoke_operator') : $view->text('operators.grant_operator') ?></button></form>
                    <?php if ($user->status === 'suspended'): ?><form method="post" action="<?= $view->escape($data['unsuspend_action']) ?>" class="inline-form"><input type="hidden" name="csrf_token" value="<?= $view->escape($data['csrf']) ?>"><input type="hidden" name="user_id" value="<?= $user->id ?>"><button class="button secondary" type="submit"><?= $view->text('operators.unsuspend') ?></button></form><?php else: ?><form method="post" action="<?= $view->escape($data['suspend_action']) ?>" class="inline-form"><input type="hidden" name="csrf_token" value="<?= $view->escape($data['csrf']) ?>"><input type="hidden" name="user_id" value="<?= $user->id ?>"><input type="hidden" name="reason" value="operator_action"><button class="button danger" type="submit"><?= $view->text('operators.suspend') ?></button></form><?php endif; ?>
                    <form method="post" action="<?= $view->escape($data['delete_action']) ?>" class="inline-form"><input type="hidden" name="csrf_token" value="<?= $view->escape($data['csrf']) ?>"><input type="hidden" name="user_id" value="<?= $user->id ?>"><button class="button danger" type="submit"><?= $view->text('operators.delete') ?></button></form>
                </div></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
</section>
