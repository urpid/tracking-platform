<?php

declare(strict_types=1);

require_once dirname(__DIR__, 4) . '/shared/tests/support/test_database_host.php';

// Synthetic read-model fixture only; never backend application code.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
ini_set('zend.exception_ignore_args', '1');
$args = getopt('', ['backend-root:', 'fixture:', 'output:']);
foreach (['backend-root', 'fixture', 'output'] as $name) {
    if (!isset($args[$name]) || !is_string($args[$name])) {
        throw new RuntimeException('Missing --' . $name);
    }
}
if (file_exists($args['output'])) {
    throw new RuntimeException('Existing fixture evidence must be preserved');
}
require $args['backend-root'] . '/vendor/autoload.php';
$config = (new TrackingPlatform\Shared\Config\RuntimeConfigLoader())->load($args['backend-root'] . '/config/runtime.php');
$fixture = json_decode(file_get_contents($args['fixture']), true, flags: JSON_THROW_ON_ERROR);
if (!trackingDeviceTestDatabaseMatches($config->database->name, $config->database->tablePrefix) || ($fixture['database'] ?? null) !== $config->database->name) {
    throw new RuntimeException('Wrong disposable database');
}
$device = $fixture['devices']['A'];
$owner = $fixture['accounts']['owner'];
$pdo = new PDO(
    'mysql:host=' . trackingTestDatabaseHost() . ';port=' . $config->database->port . ';dbname=' . $config->database->name . ';charset=utf8mb4',
    $config->database->user,
    $config->database->password,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
);
$tables = new TrackingPlatform\Shared\Database\TableNameResolver($config->database->tablePrefix);
$devices = new TrackingPlatform\Devices\PdoDeviceRepository($pdo, $tables);
$record = $devices->findByPublicId($device['public_id']);
$token = $devices->tokenByHash((new TrackingPlatform\Shared\Security\TokenService())->hash($device['token']));
if ($record === null || $record->id !== $device['id'] || $record->ownerUserId !== $owner['id']
    || !str_contains($record->name, 'SYNTHETISCH') || !str_ends_with($owner['email'], '@example.test')
    || $token === null || (int) $token['device_id'] !== $record->id || $token['status'] !== 'active') {
    throw new RuntimeException('Synthetic device, owner or token scope changed');
}
$start = new DateTimeImmutable('2026-10-16T10:00:00.000Z');
$end = $start->modify('+500 seconds');
$check = $pdo->prepare('SELECT COUNT(*) FROM ' . $tables->resolve('positions') . ' WHERE device_id=? AND measured_at BETWEEN ? AND ?');
$check->execute([$record->id, $start->format('Y-m-d H:i:s.v'), $end->format('Y-m-d H:i:s.v')]);
if ((int) $check->fetchColumn() !== 0) {
    throw new RuntimeException('Synthetic pagination time range is already used');
}
$publicId = (new TrackingPlatform\Shared\Id\PublicIdGenerator())->generate('act_');
$metadata = ['database' => $config->database->name, 'device_id' => $record->id, 'device_public_id' => $record->publicId,
    'activity_public_id' => $publicId, 'source' => 'SYNTHETIC read-model fixture; domain ingest without command/derivation hooks',
    'started_at' => $start->format('Y-m-d\TH:i:s.v\Z'), 'ended_at' => $end->format('Y-m-d\TH:i:s.v\Z'),
    'expected_positions' => 501, 'ingested_positions' => 0, 'ready' => false];
$stream = fopen($args['output'], 'x');
if ($stream === false) {
    throw new RuntimeException('Cannot create exclusive fixture evidence');
}
chmod($args['output'], 0600);
try {
    $bytes = json_encode($metadata, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT) . "\n";
    if (fwrite($stream, $bytes) !== strlen($bytes) || !fflush($stream) || !fsync($stream)) {
        throw new RuntimeException('Cannot preserve fixture intent');
    }
} finally {
    fclose($stream);
}
// Keep actual parsing/authentication/canonical storage, but do not enqueue derived tracks or commands for this read test.
$ingest = new TrackingPlatform\Positions\IngestService(new TrackingPlatform\Positions\PdoPositionRepository($pdo, $tables));
for ($offset = 0; $offset < 501; $offset += 100) {
    $batch = [];
    for ($index = $offset; $index < min(501, $offset + 100); ++$index) {
        $batch[] = ['timestamp' => $start->modify('+' . $index . ' seconds')->format('Y-m-d\TH:i:s.v\Z'),
            'latitude' => 0, 'longitude' => 0.1 + $index / 100000];
    }
    $result = $ingest->ingest($device['token'], json_encode(['current_position' => null, 'items' => $batch], JSON_THROW_ON_ERROR));
    if ($result->status !== 200) {
        throw new RuntimeException('Synthetic domain ingest failed');
    }
    $metadata['ingested_positions'] += count($batch);
}
$positions = $pdo->prepare('SELECT id,measured_at FROM ' . $tables->resolve('positions') . ' WHERE device_id=? AND usable_position=1 AND measured_at BETWEEN ? AND ? ORDER BY measured_at,id');
$positions->execute([$record->id, $start->format('Y-m-d H:i:s.v'), $end->format('Y-m-d H:i:s.v')]);
$rows = $positions->fetchAll(PDO::FETCH_ASSOC);
if (count($rows) !== 501) {
    throw new RuntimeException('Not all synthetic positions are usable');
}
$pdo->beginTransaction();
try {
    $now = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s.v');
    $activity = $pdo->prepare('INSERT INTO ' . $tables->resolve('activities')
        . ' (public_id,device_id,created_by_user_id,client_activity_id,activity_type,status,started_at,ended_at,created_at,updated_at) VALUES (?,?,?,NULL,?,?,?,?,?,?)');
    $activity->execute([$publicId, $record->id, $owner['id'], 'WLAN-Paginierung (SYNTHETISCH)', 'completed',
        $start->format('Y-m-d H:i:s.v'), $end->format('Y-m-d H:i:s.v'), $now, $now]);
    $activityId = (int) $pdo->lastInsertId();
    $link = $pdo->prepare('INSERT INTO ' . $tables->resolve('activity_positions') . ' (activity_id,position_id,created_at) VALUES (?,?,?)');
    foreach ($rows as $row) {
        $link->execute([$activityId, $row['id'], $now]);
    }
    $pdo->commit();
} catch (Throwable $error) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    throw $error;
}
$metadata += ['activity_id' => $activityId, 'position_ids' => array_map(static fn(array $row): int => (int) $row['id'], $rows)];
$metadata['ready'] = true;
$bytes = json_encode($metadata, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT) . "\n";
if (file_put_contents($args['output'], $bytes) !== strlen($bytes)) {
    throw new RuntimeException('Cannot complete fixture evidence');
}
echo json_encode(['ready' => true, 'activity_public_id' => $publicId, 'positions' => count($rows), 'device_id' => $record->id], JSON_THROW_ON_ERROR), PHP_EOL;
