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
if (!str_ends_with($database->name, '_test') || preg_match('/\A[a-z][a-z0-9_]{0,15}\z/D', $database->tablePrefix) !== 1) {
    exit(6);
}

$pdo = new PDO(
    'mysql:host=127.0.0.1;port=3306;dbname=' . $database->name . ';charset=utf8mb4',
    $database->user,
    $database->password,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
);
$prefix = $database->tablePrefix;
$quote = static fn(string $name): string => '`' . $prefix . $name . '`';
$device = $pdo->prepare('SELECT id FROM ' . $quote('devices') . ' WHERE public_id = ? LIMIT 1');
$device->execute([$argv[2]]);
$deviceId = $device->fetchColumn();
if (!is_int($deviceId) && !(is_string($deviceId) && preg_match('/\A[1-9][0-9]*\z/D', $deviceId) === 1)) {
    exit(7);
}
$deviceId = (int) $deviceId;

$now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
$points = [];
foreach ([120, 60, 1] as $index => $secondsAgo) {
    $measuredAt = $now->modify('-' . $secondsAgo . ' seconds');
    $raw = json_encode([
        'timestamp' => $measuredAt->format('Y-m-d\\TH:i:s.v\\Z'),
        'latitude' => 47.8561 + ($index * 0.001),
        'longitude' => 12.3468 + ($index * 0.001),
    ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    $points[] = [
        'measured_at' => $measuredAt,
        'latitude' => 47.8561 + ($index * 0.001),
        'longitude' => 12.3468 + ($index * 0.001),
        'raw' => $raw,
        'identity' => hash('sha256', "tracking-browser-seed\0" . $measuredAt->format('Y-m-d\\TH:i:s.v'), true),
        'payload_hash' => hash('sha256', $raw, true),
        'request_hash' => random_bytes(32),
    ];
}

$pdo->beginTransaction();
try {
    $token = random_bytes(32);
    $date = $now->format('Y-m-d H:i:s.v');
    $pdo->prepare('INSERT INTO ' . $quote('device_tokens') . ' (device_id, generation_no, token_prefix, token_hash, status, created_at) VALUES (?, 1, ?, ?, \'active\', ?)')->execute([$deviceId, 'seed-' . bin2hex(random_bytes(8)), hash('sha256', $token, true), $date]);
    $tokenId = (int) $pdo->lastInsertId();
    $positionInsert = $pdo->prepare(
        'INSERT INTO ' . $quote('positions') . ' (device_id, device_token_id, identity_kind, recording_id, identity_hash, measured_at, sequence, received_at, latitude, longitude, raw_payload, payload_hash, ingest_request_hash, batch_index, validation_status, validation_errors, usable_position, created_at)'
        . ' VALUES (?, ?, \'measured_at\', NULL, ?, ?, NULL, ?, ?, ?, ?, ?, ?, ?, \'valid_position\', \'[]\', 1, ?)',
    );
    $positionIds = [];
    foreach ($points as $point) {
        $positionInsert->execute([
            $deviceId,
            $tokenId,
            $point['identity'],
            $point['measured_at']->format('Y-m-d H:i:s.v'),
            $date,
            $point['latitude'],
            $point['longitude'],
            $point['raw'],
            $point['payload_hash'],
            $point['request_hash'],
            0,
            $date,
        ]);
        $positionIds[] = (int) $pdo->lastInsertId();
    }
    $pdo->prepare('UPDATE ' . $quote('devices') . ' SET last_contact_at = ?, last_valid_position_id = ?, updated_at = ? WHERE id = ?')->execute([$date, $positionIds[2], $date, $deviceId]);
    $trackPublicId = 'trp_browser_' . bin2hex(random_bytes(7));
    $pdo->prepare(
        'INSERT INTO ' . $quote('tracks') . ' (public_id, device_id, start_position_id, end_position_id, start_at, end_at, status, detection_method, algorithm_version, revision, manually_edited, created_at, updated_at)'
        . ' VALUES (?, ?, ?, ?, ?, ?, \'confirmed\', \'browser_seed\', \'browser-seed-v1\', 1, 0, ?, ?)',
    )->execute([
        $trackPublicId,
        $deviceId,
        $positionIds[0],
        $positionIds[2],
        $points[0]['measured_at']->format('Y-m-d H:i:s.v'),
        $points[2]['measured_at']->format('Y-m-d H:i:s.v'),
        $date,
        $date,
    ]);
    $trackId = (int) $pdo->lastInsertId();
    $trackPositionInsert = $pdo->prepare('INSERT INTO ' . $quote('track_positions') . ' (track_id, position_id, position_order) VALUES (?, ?, ?)');
    foreach ($positionIds as $order => $positionId) {
        $trackPositionInsert->execute([$trackId, $positionId, $order]);
    }
    $pdo->commit();
} catch (Throwable $exception) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    throw $exception;
}

fwrite(STDOUT, json_encode(['track_public_id' => $trackPublicId], JSON_THROW_ON_ERROR) . PHP_EOL);
