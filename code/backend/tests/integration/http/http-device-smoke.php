<?php

declare(strict_types=1);

require_once dirname(__DIR__, 4) . '/shared/tests/support/test_database_host.php';

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

use TrackingPlatform\Auth\PdoAccountStore;
use TrackingPlatform\Auth\PdoSessionStore;
use TrackingPlatform\Auth\SessionService;
use TrackingPlatform\Shared\Config\SessionConfig;
use TrackingPlatform\Shared\Database\MigrationRunnerFactory;
use TrackingPlatform\Shared\Database\PdoConnectionFactory;
use TrackingPlatform\Shared\Database\TableNameResolver;
use TrackingPlatform\Shared\Id\PublicIdGenerator;
use TrackingPlatform\Shared\Security\TokenService;
use TrackingPlatform\Shared\Storage\ProtectedFileStore;
use TrackingPlatform\Shared\Time\SystemClock;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

$options = getopt('', ['base-url:', 'table-prefix:', 'database::', 'db-user::', 'db-password-env::']);
$baseUrl = $options['base-url'] ?? null;
$prefix = $options['table-prefix'] ?? null;
$database = $options['database'] ?? 'tracking_platform_test';
$dbUser = $options['db-user'] ?? 'root';
$passwordEnv = $options['db-password-env'] ?? 'TRACKING_HTTP_DB_PASSWORD';
$password = is_string($passwordEnv) ? getenv($passwordEnv) : false;
if (!is_string($baseUrl) || !is_string($prefix) || !is_string($database) || !is_string($dbUser) || !is_string($password) || preg_match('/\A[a-z][a-z0-9_]{0,15}\z/D', $prefix) !== 1) {
    fwrite(STDERR, "Usage: php tests/integration/http/http-device-smoke.php --base-url=URL --table-prefix=PREFIX\n");
    exit(2);
}

$pdo = (new PdoConnectionFactory())->connect('mysql:host=' . trackingTestDatabaseHost() . ';port=3306;dbname=' . $database . ';charset=utf8mb4', $dbUser, $password);
$tables = new TableNameResolver($prefix);
$migrationDirectory = dirname(__DIR__, 3) . '/source/database/migrations';
$store = new ProtectedFileStore($migrationDirectory);
$runner = MigrationRunnerFactory::create($pdo, $tables, $migrationDirectory);
$runner->apply();
$now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
$date = $now->format('Y-m-d H:i:s.v');
$ids = new PublicIdGenerator();
$ownerEmail = 'http-owner-' . bin2hex(random_bytes(5)) . '@example.test';
$foreignEmail = 'http-foreign-' . bin2hex(random_bytes(5)) . '@example.test';
$users = $tables->resolve('users');
$userInsert = $pdo->prepare('INSERT INTO ' . $users . ' (public_id, email, password_hash, status, email_verified_at, preferred_locale, created_at, updated_at) VALUES (?, ?, ?, \'active\', ?, \'de\', ?, ?)');
$userInsert->execute([$ids->generate('usr_'), $ownerEmail, 'http-test-hash', $date, $date, $date]);
$ownerId = (int) $pdo->lastInsertId();
$userInsert->execute([$ids->generate('usr_'), $foreignEmail, 'http-test-hash', $date, $date, $date]);
$foreignId = (int) $pdo->lastInsertId();
$consentInsert = $pdo->prepare('INSERT INTO ' . $tables->resolve('user_legal_consents') . ' (user_id, consent_kind, version, accepted_at, source) VALUES (?, ?, ?, ?, ?)');
foreach ([$ownerId, $foreignId] as $userId) {
    $consentInsert->execute([$userId, 'terms', 'test-v1', $date, 'http-test']);
    $consentInsert->execute([$userId, 'privacy', 'test-v1', $date, 'http-test']);
}
$devices = $tables->resolve('devices');
$devicePublicId = $ids->generate('dev_');
$pdo->prepare('INSERT INTO ' . $devices . ' (public_id, owner_user_id, device_type_id, name, description, created_at, updated_at) VALUES (?, ?, NULL, ?, NULL, ?, ?)')->execute([$devicePublicId, $ownerId, 'HTTP smoke tracker', $date, $date]);
$deviceId = (int) $pdo->lastInsertId();
$tokens = new TokenService();
$deviceToken = $tokens->generate('dvt_');
$pdo->prepare('INSERT INTO ' . $tables->resolve('device_tokens') . ' (device_id, generation_no, token_prefix, token_hash, status, created_at) VALUES (?, 1, ?, ?, \'active\', ?)')->execute([$deviceId, $tokens->prefix($deviceToken), $tokens->hash($deviceToken), $date]);
$accounts = new PdoAccountStore($pdo, $tables);
$sessions = new SessionService(new PdoSessionStore($pdo, $tables), new SystemClock(), new SessionConfig('tracking_http_test_session', false, true, 'Lax', 3600, 86400), $tokens, str_repeat('k', 32), userStatus: $accounts, cookiePath: '/');
$ownerSession = $sessions->create($ownerId)->token;
$foreignSession = $sessions->create($foreignId)->token;

/**
 * @param list<string> $headers
 * @return array{status:int,body:string}
 */
function httpRequest(string $url, string $method, array $headers = [], string $body = ''): array
{
    if ($method === 'POST') {
        $headers[] = 'Content-Type: application/json';
        $headers[] = 'Content-Length: ' . strlen($body);
    }
    $context = stream_context_create(['http' => ['method' => $method, 'header' => implode("\r\n", $headers), 'content' => $body, 'ignore_errors' => true, 'timeout' => 15, 'protocol_version' => 1.1]]);
    $responseBody = file_get_contents($url, false, $context);
    if (!is_string($responseBody)) {
        throw new RuntimeException('HTTP request failed.');
    }
    $status = 0;
    foreach ($http_response_header as $header) {
        if (preg_match('/\AHTTP\/\S+\s+(\d{3})\b/', $header, $match) === 1) {
            $status = (int) $match[1];
        }
    }
    return ['status' => $status, 'body' => $responseBody];
}

$positionBody = json_encode(['current_position' => null, 'items' => [['timestamp' => $now->format('Y-m-d\TH:i:s.v\Z'), 'latitude' => 47.8561, 'longitude' => 12.3468]]], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
$position = httpRequest(rtrim($baseUrl, '/') . '?route=api%2Fv1%2Fpositions', 'POST', ['Authorization: Bearer ' . $deviceToken], $positionBody);
if ($position['status'] !== 200 || !str_contains($position['body'], '"success":true')) {
    throw new RuntimeException('Device ingest HTTP assertion failed with status ' . $position['status'] . '.');
}
$ownerRead = httpRequest(rtrim($baseUrl, '/') . '?route=api%2Fv1%2Fweb%2Fdevices%2F' . rawurlencode($devicePublicId) . '%2Fposition', 'GET', ['Cookie: tracking_http_test_session=' . rawurlencode($ownerSession)]);
if ($ownerRead['status'] !== 200 || !str_contains($ownerRead['body'], '47.8561')) {
    throw new RuntimeException('Owner read-model HTTP assertion failed with status ' . $ownerRead['status'] . ': ' . preg_replace('/[A-Za-z0-9_-]{30,}/', '[REDACTED]', $ownerRead['body']) . '.');
}
$foreignRead = httpRequest(rtrim($baseUrl, '/') . '?route=api%2Fv1%2Fweb%2Fdevices%2F' . rawurlencode($devicePublicId) . '%2Fposition', 'GET', ['Cookie: tracking_http_test_session=' . rawurlencode($foreignSession)]);
if ($foreignRead['status'] !== 403) {
    throw new RuntimeException('Foreign permission HTTP assertion failed with status ' . $foreignRead['status'] . '.');
}

echo json_encode(['status' => 'ok', 'ingest_status' => $position['status'], 'owner_read_status' => $ownerRead['status'], 'foreign_read_status' => $foreignRead['status']], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . PHP_EOL;
