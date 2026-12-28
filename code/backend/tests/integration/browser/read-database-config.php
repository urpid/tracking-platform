<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$config = require dirname(__DIR__, 2) . '/fixtures/config/database.php';
if (!is_array($config) || !is_string($config['dsn'] ?? null) || !is_string($config['user'] ?? null) || !is_string($config['password'] ?? null)) {
    exit(1);
}

$require = dirname(__DIR__, 3) . '/vendor/autoload.php';
if (!is_file($require)) {
    exit(1);
}
require $require;
$pdo = (new \TrackingPlatform\Shared\Database\PdoConnectionFactory())->connect($config['dsn'], $config['user'], $config['password']);
$database = $pdo->query('SELECT DATABASE()')->fetchColumn();
if (!is_string($database) || preg_match('/\A[a-z][a-z0-9_]*\z/D', $database) !== 1 || !str_ends_with($database, '_test')) {
    exit(1);
}

$json = json_encode(['user' => $config['user'], 'password' => $config['password'], 'host' => 'lamp-db', 'database' => $database], JSON_THROW_ON_ERROR);
fwrite(STDOUT, $json);
