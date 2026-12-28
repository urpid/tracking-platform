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
/** @var array{status: int, message: string} $data */
?>
<section class="panel narrow">
    <p class="eyebrow"><?= $view->escape((string) $data['status']) ?></p>
    <h1><?= $view->text('common.request_not_completed') ?></h1>
    <p data-form-error role="alert"><?= $view->escape($data['message']) ?></p>
    <div class="form-feedback-actions">
        <button class="button secondary" type="button" data-history-back><?= $view->text('common.back') ?></button>
        <a class="button secondary" href="index.php"><?= $view->text('common.home') ?></a>
    </div>
</section>
