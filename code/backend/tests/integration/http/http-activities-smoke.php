<?php

declare(strict_types=1);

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
use TrackingPlatform\Shared\Time\SystemClock;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

/** @return array{base_url: string, prefix: string, database: string, db_host: string, db_user: string, password: string, seed_file: string|null, seed_only: bool} */
function activitySmokeArguments(): array
{
    $options = getopt('', ['base-url:', 'table-prefix:', 'database::', 'db-host::', 'db-user::', 'db-password-env::', 'seed-file::', 'seed-only', 'help']);
    if ($options === false) {
        throw new RuntimeException('Unable to read command-line options.');
    }
    if (array_key_exists('help', $options)) {
        echo "Usage: php tests/integration/http/http-activities-smoke.php --base-url=URL --table-prefix=PREFIX\n";
        exit(0);
    }
    $baseUrl = $options['base-url'] ?? null;
    $prefix = $options['table-prefix'] ?? null;
    $database = $options['database'] ?? 'tracking_platform_test';
    $dbHost = $options['db-host'] ?? '127.0.0.1';
    $dbUser = $options['db-user'] ?? 'root';
    $passwordEnv = $options['db-password-env'] ?? 'TRACKING_HTTP_DB_PASSWORD';
    if (!is_string($baseUrl) || !preg_match('~\Ahttps?://[^?]+/index\.php\z~D', $baseUrl) || !is_string($prefix) || preg_match('/\A[a-z][a-z0-9_]{0,15}\z/D', $prefix) !== 1 || !is_string($database) || !is_string($dbHost) || !is_string($dbUser) || !is_string($passwordEnv)) {
        throw new RuntimeException('The HTTP activity smoke options are invalid.');
    }
    $password = getenv($passwordEnv);
    if (!is_string($password)) {
        throw new RuntimeException('The database password environment variable is missing.');
    }

    $seedFile = $options['seed-file'] ?? null;
    if ($seedFile !== null && (!is_string($seedFile) || !str_starts_with($seedFile, '/tmp/'))) {
        throw new RuntimeException('The seed file must be under /tmp.');
    }

    return ['base_url' => $baseUrl, 'prefix' => $prefix, 'database' => $database, 'db_host' => $dbHost, 'db_user' => $dbUser, 'password' => $password, 'seed_file' => $seedFile, 'seed_only' => array_key_exists('seed-only', $options)];
}

/**
 * @param list<string> $headers
 * @return array{status:int,body:string}
 */
function activityHttpRequest(string $url, string $method, array $headers = []): array
{
    $context = stream_context_create(['http' => ['method' => $method, 'header' => implode("\r\n", $headers), 'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 20, 'protocol_version' => 1.1]]);
    $body = @file_get_contents($url, false, $context);
    $responseHeaders = $http_response_header;
    if (!is_string($body)) {
        throw new RuntimeException('Apache activity request failed.');
    }
    $status = 0;
    foreach ($responseHeaders as $header) {
        if (preg_match('/\AHTTP\/\S+\s+(\d{3})\b/', $header, $match) === 1) {
            $status = (int) $match[1];
        }
    }
    return ['status' => $status, 'body' => $body];
}

/** @param array{status:int,body:string} $response */
function activityStatus(array $response, int $expected, string $label): void
{
    if ($response['status'] !== $expected) {
        throw new RuntimeException($label . ' expected HTTP ' . $expected . ', got HTTP ' . $response['status'] . '.');
    }
}

function activityUser(PdoAccountStore $accounts, string $label, string $date): int
{
    $statement = $accounts->createPendingUser('activity-http-' . $label . '-' . bin2hex(random_bytes(4)) . '@example.test', 'activity-http-hash', 'de', new DateTimeImmutable($date, new DateTimeZone('UTC')));
    return $accounts->activateUser($statement->id, new DateTimeImmutable($date, new DateTimeZone('UTC')))->id;
}

/** @return array{owner:int, reader:int, manager:int, foreign:int, operator:int, device:int, device_public:string, activity_public:string, owner_session:string, reader_session:string, manager_session:string, foreign_session:string, operator_session:string} */
function seedActivities(PDO $pdo, TableNameResolver $tables, string $date): array
{
    $accounts = new PdoAccountStore($pdo, $tables);
    $owner = activityUser($accounts, 'owner', $date);
    $reader = activityUser($accounts, 'reader', $date);
    $manager = activityUser($accounts, 'manager', $date);
    $foreign = activityUser($accounts, 'foreign', $date);
    $operator = activityUser($accounts, 'operator', $date);
    $consents = $pdo->prepare('INSERT INTO ' . $tables->resolve('user_legal_consents') . ' (user_id, consent_kind, version, accepted_at, source) VALUES (?, ?, ?, ?, ?)');
    foreach ([$owner, $reader, $manager, $foreign, $operator] as $userId) {
        $consents->execute([$userId, 'terms', 'test-v1', $date, 'activity-http']);
        $consents->execute([$userId, 'privacy', 'test-v1', $date, 'activity-http']);
    }
    $pdo->prepare('INSERT INTO ' . $tables->resolve('user_roles') . ' (user_id, role_key, granted_by_user_id, granted_at, revoked_at) VALUES (?, ?, ?, ?, NULL)')->execute([$operator, 'operator', $operator, $date]);
    $devicePublic = (new PublicIdGenerator())->generate('dev_');
    $pdo->prepare('INSERT INTO ' . $tables->resolve('devices') . ' (public_id, owner_user_id, device_type_id, name, description, created_at, updated_at) VALUES (?, ?, NULL, ?, NULL, ?, ?)')->execute([$devicePublic, $owner, 'Apache activity tracker', $date, $date]);
    $device = (int) $pdo->lastInsertId();
    $tokens = new TokenService();
    $deviceToken = $tokens->generate('dvt_');
    $pdo->prepare('INSERT INTO ' . $tables->resolve('device_tokens') . ' (device_id, generation_no, token_prefix, token_hash, status, created_at) VALUES (?, 1, ?, ?, \'active\', ?)')->execute([$device, $tokens->prefix($deviceToken), $tokens->hash($deviceToken), $date]);
    $grants = $pdo->prepare('INSERT INTO ' . $tables->resolve('device_access_grants') . ' (owner_user_id, grantee_user_id, scope_kind, device_id, permission, created_at, revoked_at, revoked_by_user_id) VALUES (?, ?, \'device\', ?, ?, ?, NULL, NULL)');
    $grants->execute([$owner, $reader, $device, 'read', $date]);
    $grants->execute([$owner, $manager, $device, 'manage', $date]);
    $positionIds = [];
    $positions = $pdo->prepare('INSERT INTO ' . $tables->resolve('positions') . ' (device_id, device_token_id, identity_kind, recording_id, identity_hash, measured_at, sequence, received_at, latitude, longitude, raw_payload, payload_hash, ingest_request_hash, batch_index, validation_status, validation_errors, usable_position, created_at) VALUES (?, (SELECT id FROM ' . $tables->resolve('device_tokens') . ' WHERE device_id = ? LIMIT 1), \'measured_at\', NULL, ?, ?, NULL, ?, ?, ?, ?, ?, ?, ?, \'valid_position\', \'[]\', 1, ?)');
    for ($index = 0; $index < 3; $index++) {
        $measured = sprintf('2026-10-15 11:%02d:00.000', $index);
        $positions->execute([$device, $device, random_bytes(32), $measured, $measured, 47.8561 + ($index / 10000), 12.3468, '{}', random_bytes(32), random_bytes(32), $index, $measured]);
        $positionIds[] = (int) $pdo->lastInsertId();
    }
    $activityPublic = (new PublicIdGenerator())->generate('act_');
    $pdo->prepare('INSERT INTO ' . $tables->resolve('activities') . ' (public_id, device_id, created_by_user_id, client_activity_id, activity_type, status, started_at, ended_at, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')->execute([$activityPublic, $device, $owner, 'client-http-activity', 'training', 'completed', '2026-10-15 11:00:00.000', '2026-10-15 11:30:00.000', $date, $date]);
    $activityId = (int) $pdo->lastInsertId();
    $links = $pdo->prepare('INSERT INTO ' . $tables->resolve('activity_positions') . ' (activity_id, position_id, created_at) VALUES (?, ?, ?)');
    foreach ($positionIds as $positionId) {
        $links->execute([$activityId, $positionId, $date]);
    }
    $secondActivity = (new PublicIdGenerator())->generate('act_');
    $pdo->prepare('INSERT INTO ' . $tables->resolve('activities') . ' (public_id, device_id, created_by_user_id, client_activity_id, activity_type, status, started_at, ended_at, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, NULL, NULL, ?, ?)')->execute([$secondActivity, $device, $owner, 'client-http-second', 'training', 'active', $date, $date]);
    $sessions = new SessionService(new PdoSessionStore($pdo, $tables), new SystemClock(), new SessionConfig('tracking_http_test_session', false, true, 'Lax', 3600, 86400), $tokens, str_repeat('s', 32), userStatus: $accounts, cookiePath: '/');

    return ['owner' => $owner, 'reader' => $reader, 'manager' => $manager, 'foreign' => $foreign, 'operator' => $operator, 'device' => $device, 'device_public' => $devicePublic, 'activity_public' => $activityPublic, 'owner_session' => $sessions->create($owner)->token, 'reader_session' => $sessions->create($reader)->token, 'manager_session' => $sessions->create($manager)->token, 'foreign_session' => $sessions->create($foreign)->token, 'operator_session' => $sessions->create($operator)->token];
}

try {
    $arguments = activitySmokeArguments();
    $tables = new TableNameResolver($arguments['prefix']);
    $pdo = (new PdoConnectionFactory())->connect('mysql:host=' . $arguments['db_host'] . ';port=3306;dbname=' . $arguments['database'] . ';charset=utf8mb4', $arguments['db_user'], $arguments['password']);
    $migrationDirectory = dirname(__DIR__, 3) . '/source/database/migrations';
    MigrationRunnerFactory::create($pdo, $tables, $migrationDirectory)->apply();
    $seed = seedActivities($pdo, $tables, '2026-10-15 12:00:00.000');
    if ($arguments['seed_file'] !== null) {
        if (file_put_contents($arguments['seed_file'], json_encode($seed, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), LOCK_EX) === false) {
            throw new RuntimeException('The activity seed file could not be written.');
        }
        chmod($arguments['seed_file'], 0600);
    }
    if ($arguments['seed_only']) {
        echo '{"status":"seeded"}' . PHP_EOL;
        exit(0);
    }
    $base = $arguments['base_url'];
    $listUrl = $base . '?route=' . rawurlencode('api/v1/web/devices/' . $seed['device_public'] . '/activities') . '&limit=1&offset=0';
    $detailUrl = $base . '?route=' . rawurlencode('api/v1/web/devices/' . $seed['device_public'] . '/activities/' . $seed['activity_public']) . '&limit=2&offset=0';
    $browserListUrl = $base . '?route=' . rawurlencode('de/geraete/' . $seed['device_public'] . '/aktivitaeten');
    $ownerList = activityHttpRequest($listUrl, 'GET', ['Cookie: tracking_http_test_session=' . rawurlencode($seed['owner_session'])]);
    activityStatus($ownerList, 200, 'Owner activity list');
    if (!str_contains($ownerList['body'], '"has_more":true')) {
        throw new RuntimeException('Owner activity pagination response is incomplete.');
    }
    $readerDetail = activityHttpRequest($detailUrl, 'GET', ['Cookie: tracking_http_test_session=' . rawurlencode($seed['reader_session'])]);
    activityStatus($readerDetail, 200, 'Reader activity detail');
    if (!str_contains($readerDetail['body'], '"has_more":true') || !str_contains($readerDetail['body'], '47.8561')) {
        throw new RuntimeException('Reader activity detail pagination response is incomplete.');
    }
    $managerDetail = activityHttpRequest($detailUrl, 'GET', ['Cookie: tracking_http_test_session=' . rawurlencode($seed['manager_session'])]);
    activityStatus($managerDetail, 200, 'Manager activity detail');
    $browserList = activityHttpRequest($browserListUrl, 'GET', ['Cookie: tracking_http_test_session=' . rawurlencode($seed['owner_session'])]);
    activityStatus($browserList, 200, 'Owner activity browser list');
    if (!str_contains($browserList['body'], 'Apache activity tracker')) {
        throw new RuntimeException('Activity browser list did not render the device.');
    }
    $foreign = activityHttpRequest($listUrl, 'GET', ['Cookie: tracking_http_test_session=' . rawurlencode($seed['foreign_session'])]);
    activityStatus($foreign, 403, 'Foreign activity list');
    $operator = activityHttpRequest($listUrl, 'GET', ['Cookie: tracking_http_test_session=' . rawurlencode($seed['operator_session'])]);
    activityStatus($operator, 403, 'Operator activity list without grant');
    $anonymous = activityHttpRequest($listUrl, 'GET');
    activityStatus($anonymous, 401, 'Anonymous activity list');
    $unknown = activityHttpRequest($base . '?route=' . rawurlencode('api/v1/web/devices/' . $seed['device_public'] . '/activities/act_unknown'), 'GET', ['Cookie: tracking_http_test_session=' . rawurlencode($seed['owner_session'])]);
    activityStatus($unknown, 404, 'Unknown activity detail');
    $mutation = activityHttpRequest($listUrl, 'POST', ['Cookie: tracking_http_test_session=' . rawurlencode($seed['owner_session'])]);
    activityStatus($mutation, 405, 'Activity mutation route');
    echo json_encode(['status' => 'ok', 'owner_list_status' => $ownerList['status'], 'reader_detail_status' => $readerDetail['status'], 'manager_detail_status' => $managerDetail['status'], 'browser_list_status' => $browserList['status'], 'foreign_status' => $foreign['status'], 'operator_status' => $operator['status'], 'anonymous_status' => $anonymous['status'], 'unknown_status' => $unknown['status'], 'mutation_status' => $mutation['status'], 'pagination_checked' => true], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . PHP_EOL;
} catch (Throwable $error) {
    fwrite(STDERR, 'http-activities-smoke: ' . $error->getMessage() . PHP_EOL);
    exit(1);
}
