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
/** @var array{link: string, back_action?: string} $data */
?>
<section class="panel narrow">
    <h1><?= $view->text('sharing.share_link_created') ?></h1>
    <p><?= $view->text('sharing.copy_this_link_now_the_token_will_not_be_shown') ?></p>
    <p><?= $view->text('sharing.recipients_can_forward_this_link_anyone_holding_it_can_see') ?></p>
    <p><a id="share-link" href="<?= $view->escape($data['link']) ?>"><?= $view->escape($data['link']) ?></a></p>
    <?php if (is_string($data['back_action'] ?? null)): ?><p><a class="button secondary" href="<?= $view->escape($data['back_action']) ?>"><?= $view->text('common.back') ?></a></p><?php endif; ?>
</section>
