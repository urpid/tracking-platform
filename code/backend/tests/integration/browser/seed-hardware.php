<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
if ($argc !== 3 || !is_string($argv[1]) || !is_string($argv[2])) {
    exit(2);
}
$serverDirectory = rtrim($argv[1], '/');
$root = dirname(__DIR__, 3);
require $root . '/vendor/autoload.php';
$artifactRoot = realpath(getenv('TRACKING_SETUP_ARTIFACT_ROOT') ?: $root . '/tests/_artifacts/http');
$resolvedServer = realpath($serverDirectory);
if ($artifactRoot === false || $resolvedServer === false || !str_starts_with($resolvedServer . '/', $artifactRoot . '/')) {
    exit(3);
}
try {
    $config = (new \TrackingPlatform\Shared\Config\RuntimeConfigLoader())->load($resolvedServer . '/config/runtime.php', 'development');
} catch (Throwable) {
    exit(4);
}
$database = $config->database;
if (!str_ends_with($database->name, '_test')) {
    exit(5);
}
$pdo = new PDO(
    'mysql:host=127.0.0.1;port=3306;dbname=' . $database->name . ';charset=utf8mb4',
    $database->user,
    $database->password,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
);
$prefix = $database->tablePrefix;
$device = $pdo->prepare('SELECT id FROM `' . $prefix . 'devices` WHERE public_id = ? LIMIT 1');
$device->execute([$argv[2]]);
$deviceId = $device->fetchColumn();
if ($deviceId === false) {
    exit(6);
}
$now = gmdate('Y-m-d H:i:s') . '.000';
$hardware = $pdo->prepare(
    'INSERT INTO `' . $prefix . 'device_hardware_state` (device_id, hardware_instance, board_target, board_revision, mcu, mcu_revision, flash_bytes, psram_bytes, modem, modem_firmware, firmware_version, firmware_build, reported_at, updated_at)'
    . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    . ' ON DUPLICATE KEY UPDATE board_target = VALUES(board_target), board_revision = VALUES(board_revision), reported_at = VALUES(reported_at), updated_at = VALUES(updated_at)',
);
$hardware->execute([(int) $deviceId, 'browser-h707', 'h707', '', 'browser-mcu', null, null, null, '', '', '0.0.0', 'browser', $now, $now]);
