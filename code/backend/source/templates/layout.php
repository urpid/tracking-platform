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
/** @var array{title: string, content: string, navigation?: array<string, mixed>, footer_links?: list<array{label: string, url: string}>} $data */
$navigation = $data['navigation'] ?? [];
$footerLinks = $data['footer_links'] ?? [];
$authenticated = ($navigation['authenticated'] ?? false) === true;
$operator = ($navigation['operator'] ?? false) === true;
$publicLanguageRoutes = $navigation['public_language_routes'] ?? [];
?>
<!doctype html>
<html lang="<?= $view->escape($view->locale) ?>">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <?php if ($data['login_page'] ?? false): ?>
    <meta name="description" content="JustWeird Tracking Platform">
    <meta name="robots" content="index, nofollow">
    <?php else: ?>
    <meta name="robots" content="noindex, nofollow">
    <?php endif; ?>
    <title><?= $view->escape($data['title']) ?> · Tracking Platform</title>
    <link rel="icon" href="data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 64 64'%3E%3Ccircle cx='32' cy='32' r='28' fill='%230f766e'/%3E%3Ccircle cx='32' cy='32' r='16' fill='none' stroke='%23fff' stroke-width='5'/%3E%3Ccircle cx='32' cy='32' r='6' fill='%23fff'/%3E%3C/svg%3E">
    <link rel="stylesheet" href="assets/app.css?v=40">
    <script type="application/json" id="tracking-translations"><?= \TrackingPlatform\Shared\I18n\Translator::browserMessages() ?></script>
    <script src="assets/vendor/jquery/jquery.min.js?v=4.0.0" defer></script>
    <script src="assets/translations.js?v=2" defer></script>
    <script src="assets/local-time.js?v=2" defer></script>
    <script src="assets/form-feedback.js?v=5" defer></script>
</head>
<body>
<a class="skip-link" href="#main"><?= $view->text('common.skip_to_content') ?></a>
<header class="site-header">
    <a class="brand" href="index.php"><span class="brand-symbol" aria-hidden="true">◎</span> Tracking Platform</a>
    <a class="flasher-link" href="assets/flasher/" target="_blank" rel="noopener"><?= $view->text('common.usb_flasher') ?></a>
</header>
<?php if ($authenticated): ?>
<nav class="site-nav" aria-label="<?= $view->text('common.main_navigation') ?>">
    <div class="site-nav-inner">
        <a href="<?= $view->escape($view->route($view->locale === 'en' ? 'en/devices' : 'de/geraete')) ?>"><?= $view->text('devices.title') ?></a>
        <a href="<?= $view->escape($view->route($view->locale === 'en' ? 'en/device-types' : 'de/geraetetypen')) ?>"><?= $view->text('device_types.title') ?></a>
        <a href="<?= $view->escape($view->route($view->locale === 'en' ? 'en/shares' : 'de/freigaben')) ?>"><?= $view->text('sharing.shares') ?></a>
        <?php if ($operator): ?>
            <a href="<?= $view->escape($view->route($view->locale === 'en' ? 'en/firmware' : 'de/firmware')) ?>"><?= $view->text('firmware.firmware') ?></a>
            <a href="<?= $view->escape($view->route($view->locale . '/apn-data')) ?>"><?= $view->text('apn_data.apn_data') ?></a>
            <a href="<?= $view->escape($view->route($view->locale === 'en' ? 'en/users' : 'de/benutzer')) ?>"><?= $view->text('common.users') ?></a>
            <a href="<?= $view->escape($view->route($view->locale === 'en' ? 'en/system/update' : 'de/system/aktualisierung')) ?>"><?= $view->text('common.system_update_navigation') ?></a>
            <a href="<?= $view->escape($view->route($view->locale === 'en' ? 'en/system/settings' : 'de/system/einstellungen')) ?>"><?= $view->text('common.system_settings_navigation') ?></a>
        <?php endif; ?>
        <a href="<?= $view->escape($view->route($view->locale === 'en' ? 'en/account' : 'de/konto')) ?>"><?= $view->text('auth.account') ?></a>
        <?php if (is_string($navigation['logout_action'] ?? null) && is_string($navigation['csrf'] ?? null)): ?>
            <form method="post" action="<?= $view->escape($navigation['logout_action']) ?>" class="nav-logout"><input type="hidden" name="csrf_token" value="<?= $view->escape($navigation['csrf']) ?>"><button type="submit"><?= $view->text('auth.sign_out') ?></button></form>
        <?php endif; ?>
    </div>
</nav>
<?php elseif (is_array($publicLanguageRoutes) && is_string($publicLanguageRoutes['de'] ?? null) && is_string($publicLanguageRoutes['en'] ?? null)): ?>
<nav class="public-language" aria-label="<?= $view->text('auth.language') ?>">
    <a href="<?= $view->escape($publicLanguageRoutes['de']) ?>" lang="de"><?= $view->text('language.de') ?></a>
    <a href="<?= $view->escape($publicLanguageRoutes['en']) ?>" lang="en"><?= $view->text('language.en') ?></a>
</nav>
<?php endif; ?>
<main id="main" class="page">
    <?= $data['content'] ?>
</main>
<footer class="site-footer">
    <span>Tracking Platform · <?= $view->text('common.your_devices_your_data') ?></span>
    <?php if ($footerLinks !== []): ?>
        <nav class="site-footer-links" aria-label="<?= $view->text('common.footer_legal_navigation') ?>">
            <?php foreach ($footerLinks as $link): ?>
                <a href="<?= $view->escape($link['url']) ?>"><?= $view->escape($link['label']) ?></a>
            <?php endforeach; ?>
        </nav>
    <?php endif; ?>
</footer>
</body>
</html>
