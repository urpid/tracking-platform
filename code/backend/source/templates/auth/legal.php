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
/** @var array{title: string, version: string, sections: list<array{kind: 'heading'|'paragraph', text: string}>, authenticated: bool, back_url: string, login_url: string, setup_mode?: bool, legal_kind?: string} $data */
$isImprint = ($data['legal_kind'] ?? '') === 'imprint';
?>
<section class="page-intro">
    <p class="eyebrow">Tracking Platform</p>
    <h1><?= $view->escape($data['title']) ?></h1>
    <?php if ($data['version'] !== ''): ?>
        <p><?= $view->text('auth.legal_document_version') . $view->escape($data['version']) ?></p>
    <?php endif; ?>
</section>
<article class="panel narrow">
    <?php foreach ($data['sections'] as $section): ?>
        <?php if ($section['kind'] === 'heading'): ?>
            <h2><?= $view->escape($section['text']) ?></h2>
        <?php else: ?>
            <p><?= nl2br($view->escape($section['text']), false) ?></p>
        <?php endif; ?>
    <?php endforeach; ?>
    <p class="field-note">
        <?php if (($data['setup_mode'] ?? false) === true): ?>
            <a href="<?= $view->escape($data['back_url']) ?>"><?= $view->text('setup.back_to_setup') ?></a>
        <?php elseif (!$data['authenticated'] && $isImprint): ?>
            <a href="<?= $view->escape($data['login_url']) ?>"><?= $view->text('auth.go_to_sign_in') ?></a>
        <?php else: ?>
            <a href="<?= $view->escape($data['back_url']) ?>"><?= $view->text($data['authenticated'] ? 'auth.back_to_account' : 'auth.back_to_registration') ?></a>
            <?php if (!$data['authenticated']): ?>
                · <a href="<?= $view->escape($data['login_url']) ?>"><?= $view->text('auth.go_to_sign_in') ?></a>
            <?php endif; ?>
        <?php endif; ?>
    </p>
</article>
