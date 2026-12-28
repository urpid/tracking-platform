<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

use TrackingPlatform\Auth\PdoAccountStore;
use TrackingPlatform\Auth\PdoSessionStore;
use TrackingPlatform\Auth\PasswordService;
use TrackingPlatform\Auth\SessionService;
use TrackingPlatform\Devices\DeviceDeletionService;
use TrackingPlatform\Devices\DeviceService;
use TrackingPlatform\Devices\PdoDeviceRepository;
use TrackingPlatform\Sharing\PdoSharingRepository;
use TrackingPlatform\Sharing\SharingService;
use TrackingPlatform\Shared\Config\LimitsConfig;
use TrackingPlatform\Shared\Config\SessionConfig;
use TrackingPlatform\Shared\Database\MigrationRunnerFactory;
use TrackingPlatform\Shared\Database\PdoConnectionFactory;
use TrackingPlatform\Shared\Database\TableNameResolver;
use TrackingPlatform\Shared\Security\TokenService;
use TrackingPlatform\Shared\Time\SystemClock;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

/** @return array{base_url:string,prefix:string,database:string,db_host:string,db_user:string,password:string} */
function sharingSmokeArguments(): array
{
    $options = getopt('', ['base-url:', 'table-prefix:', 'database::', 'db-host::', 'db-user::', 'db-password-env::', 'help']);
    if ($options === false) {
        throw new RuntimeException('Unable to read command-line options.');
    }
    if (array_key_exists('help', $options)) {
        echo "Usage: php tests/integration/http/http-sharing-smoke.php --base-url=URL --table-prefix=PREFIX\n";
        exit(0);
    }
    $base = $options['base-url'] ?? null;
    $prefix = $options['table-prefix'] ?? null;
    $database = $options['database'] ?? 'tracking_platform_test';
    $dbHost = $options['db-host'] ?? '127.0.0.1';
    $dbUser = $options['db-user'] ?? 'root';
    $passwordEnv = $options['db-password-env'] ?? 'TRACKING_HTTP_DB_PASSWORD';
    $password = is_string($passwordEnv) ? getenv($passwordEnv) : false;
    if (!is_string($base) || !preg_match('~\Ahttps?://[^?]+/index\.php\z~D', $base) || !is_string($prefix) || preg_match('/\A[a-z][a-z0-9_]{0,15}\z/D', $prefix) !== 1 || !is_string($database) || !is_string($dbHost) || !is_string($dbUser) || !is_string($password)) {
        throw new RuntimeException('The sharing smoke options are invalid.');
    }

    return ['base_url' => $base, 'prefix' => $prefix, 'database' => $database, 'db_host' => $dbHost, 'db_user' => $dbUser, 'password' => $password];
}

/**
 * @param list<string> $headers
 * @return array{status:int,body:string,headers:list<string>}
 */
function sharingHttpRequest(string $url, string $method, array $headers = [], string $body = ''): array
{
    if ($body !== '') {
        $headers[] = 'Content-Length: ' . strlen($body);
    }
    $context = stream_context_create(['http' => ['method' => $method, 'header' => implode("\r\n", $headers), 'content' => $body, 'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 20, 'protocol_version' => 1.1]]);
    $responseBody = @file_get_contents($url, false, $context);
    $responseHeaders = $http_response_header;
    if (!is_string($responseBody)) {
        throw new RuntimeException('Apache sharing request failed.');
    }
    $status = 0;
    foreach ($responseHeaders as $header) {
        if (preg_match('/\AHTTP\/\S+\s+(\d{3})\b/', $header, $match) === 1) {
            $status = (int) $match[1];
        }
    }
    return ['status' => $status, 'body' => $responseBody, 'headers' => $responseHeaders];
}

/** @param array{status:int,body:string,headers:list<string>} $response */
function sharingStatus(array $response, int $expected, string $label): void
{
    if ($response['status'] !== $expected) {
        throw new RuntimeException($label . ' expected HTTP ' . $expected . ', got HTTP ' . $response['status'] . '.');
    }
}

/** @param array{status:int,body:string,headers:list<string>} $response */
function sharingHeader(array $response, string $name, string $expected, string $label): void
{
    foreach ($response['headers'] as $header) {
        if (str_starts_with(strtolower($header), strtolower($name) . ':') && trim(substr($header, strlen($name) + 1)) === $expected) {
            return;
        }
    }
    throw new RuntimeException($label . ' missing expected ' . $name . ' header.');
}

/** @param array{status:int,body:string,headers:list<string>} $response */
function sharingHeaderContains(array $response, string $name, string $expected, string $label): void
{
    foreach ($response['headers'] as $header) {
        if (str_starts_with(strtolower($header), strtolower($name) . ':') && str_contains($header, $expected)) {
            return;
        }
    }
    throw new RuntimeException($label . ' missing expected content in ' . $name . ' header.');
}

/** @return array{owner:int,operator:int,device_public:string,owner_session:string,operator_session:string,token_one:string,token_two:string,link_one_id:int,empty_token:string,deleted_device_id:int,deleted_device_token:string} */
function seedSharing(PDO $pdo, TableNameResolver $tables): array
{
    $now = new DateTimeImmutable('2026-10-15 12:00:00.000', new DateTimeZone('UTC'));
    $date = $now->format('Y-m-d H:i:s.v');
    $passwords = new PasswordService(str_repeat('s', 32), false);
    $accounts = new PdoAccountStore($pdo, $tables);
    $ownerPending = $accounts->createPendingUser('sharing-http-owner-' . bin2hex(random_bytes(4)) . '@example.test', $passwords->hash('sharing owner password 12'), 'de', $now);
    $owner = $accounts->activateUser($ownerPending->id, $now)->id;
    $operatorPending = $accounts->createPendingUser('sharing-http-operator-' . bin2hex(random_bytes(4)) . '@example.test', $passwords->hash('sharing operator password 12'), 'de', $now);
    $operator = $accounts->activateUser($operatorPending->id, $now)->id;
    foreach ([$owner, $operator] as $userId) {
        $accounts->addLegalConsent($userId, 'terms', 'test-v1', 'sharing-http', $now);
        $accounts->addLegalConsent($userId, 'privacy', 'test-v1', 'sharing-http', $now);
    }
    $pdo->prepare('INSERT INTO ' . $tables->resolve('user_roles') . ' (user_id, role_key, granted_by_user_id, granted_at, revoked_at) VALUES (?, ?, ?, ?, NULL)')->execute([$operator, 'operator', $operator, $date]);
    $deviceRepository = new PdoDeviceRepository($pdo, $tables);
    $devices = new DeviceService($deviceRepository, new \TrackingPlatform\Auth\AccessPolicy(new \TrackingPlatform\Auth\PdoAccessRepository($pdo, $tables)), $accounts, new DeviceDeletionService($deviceRepository), new LimitsConfig(10, 100), new SystemClock());
    $device = $devices->create($owner, $owner, 'Apache sharing tracker');
    $emptyDevice = $devices->create($owner, $owner, 'Apache empty tracker');
    $deletedDevice = $devices->create($owner, $owner, 'Apache deleted tracker');
    $tokens = new TokenService();
    $deviceToken = $tokens->generate('dvt_');
    $emptyToken = $tokens->generate('dvt_');
    $deletedToken = $tokens->generate('dvt_');
    $devices->importToken($owner, $device->id, $deviceToken);
    $devices->importToken($owner, $emptyDevice->id, $emptyToken);
    $devices->importToken($owner, $deletedDevice->id, $deletedToken);
    $tokenId = $pdo->prepare('SELECT id FROM ' . $tables->resolve('device_tokens') . ' WHERE device_id = ? ORDER BY id DESC LIMIT 1');
    $tokenId->execute([$device->id]);
    $deviceTokenId = (int) $tokenId->fetchColumn();
    $position = $pdo->prepare('INSERT INTO ' . $tables->resolve('positions') . ' (device_id, device_token_id, identity_kind, recording_id, identity_hash, measured_at, sequence, received_at, latitude, longitude, raw_payload, payload_hash, ingest_request_hash, batch_index, validation_status, validation_errors, usable_position, created_at) VALUES (?, ?, \'measured_at\', NULL, ?, ?, NULL, ?, ?, ?, ?, ?, ?, 0, \'valid_position\', \'[]\', 1, ?)');
    $position->execute([$device->id, $deviceTokenId, random_bytes(32), '2026-10-15 11:59:00.000', $date, 47.8561, 12.3468, '{"telemetry":{"signal_dbm":-70}}', random_bytes(32), random_bytes(32), $date]);
    $pdo->prepare('UPDATE ' . $tables->resolve('devices') . ' SET last_valid_position_id = ? WHERE id = ?')->execute([(int) $pdo->lastInsertId(), $device->id]);
    $tokenId->execute([$deletedDevice->id]);
    $position->execute([$deletedDevice->id, (int) $tokenId->fetchColumn(), random_bytes(32), '2026-10-15 11:59:00.000', $date, 47.8561, 12.3468, '{}', random_bytes(32), random_bytes(32), $date]);
    $pdo->prepare('UPDATE ' . $tables->resolve('devices') . ' SET last_valid_position_id = ? WHERE id = ?')->execute([(int) $pdo->lastInsertId(), $deletedDevice->id]);
    $sharing = new SharingService(new PdoSharingRepository($pdo, $tables), new \TrackingPlatform\Auth\AccessPolicy(new \TrackingPlatform\Auth\PdoAccessRepository($pdo, $tables)), new SystemClock(), $tokens);
    $one = $sharing->createAnonymousLink($owner, $device->id, 'First named link');
    $two = $sharing->createAnonymousLink($owner, $device->id, 'Second named link');
    $empty = $sharing->createAnonymousLink($owner, $emptyDevice->id, 'Empty device link');
    $deleted = $sharing->createAnonymousLink($owner, $deletedDevice->id, 'Deleted device link');
    $sessions = new SessionService(new PdoSessionStore($pdo, $tables), new SystemClock(), new SessionConfig('tracking_http_test_session', false, true, 'Lax', 3600, 86400), $tokens, str_repeat('s', 32), userStatus: $accounts, cookiePath: '/');

    return ['owner' => $owner, 'operator' => $operator, 'device_public' => $device->publicId, 'owner_session' => $sessions->create($owner)->token, 'operator_session' => $sessions->create($operator)->token, 'token_one' => $one['token'], 'token_two' => $two['token'], 'link_one_id' => $one['link']->id, 'empty_token' => $empty['token'], 'deleted_device_id' => $deletedDevice->id, 'deleted_device_token' => $deleted['token']];
}

try {
    $arguments = sharingSmokeArguments();
    $tables = new TableNameResolver($arguments['prefix']);
    $pdo = (new PdoConnectionFactory())->connect('mysql:host=' . $arguments['db_host'] . ';port=3306;dbname=' . $arguments['database'] . ';charset=utf8mb4', $arguments['db_user'], $arguments['password']);
    $migrationDirectory = dirname(__DIR__, 3) . '/source/database/migrations';
    MigrationRunnerFactory::create($pdo, $tables, $migrationDirectory)->apply();
    $seed = seedSharing($pdo, $tables);
    $base = $arguments['base_url'];
    $publicPage = sharingHttpRequest($base . '?route=' . rawurlencode('de/freigabe'), 'GET');
    sharingStatus($publicPage, 200, 'Public share page');
    sharingHeader($publicPage, 'Cache-Control', 'private, no-store', 'Public share page');
    sharingHeader($publicPage, 'Referrer-Policy', 'strict-origin-when-cross-origin', 'Public share page');
    sharingHeader($publicPage, 'X-Robots-Tag', 'noindex, nofollow, noarchive', 'Public share page');
    sharingHeaderContains($publicPage, 'Content-Security-Policy', "default-src 'self'", 'Public share page');
    $positionUrl = $base . '?route=' . rawurlencode('api/v1/public/share-position');
    $valid = sharingHttpRequest($positionUrl, 'POST', ['Content-Type: application/json'], json_encode(['token' => $seed['token_one']], JSON_THROW_ON_ERROR));
    sharingStatus($valid, 200, 'Valid anonymous position');
    sharingHeader($valid, 'Cache-Control', 'private, no-store', 'Valid anonymous position');
    sharingHeader($valid, 'X-Robots-Tag', 'noindex, nofollow, noarchive', 'Valid anonymous position');
    sharingHeaderContains($valid, 'Content-Security-Policy', "default-src 'self'", 'Valid anonymous position');
    $decoded = json_decode($valid['body'], true, 8, JSON_THROW_ON_ERROR);
    if (!is_array($decoded) || array_keys($decoded) !== ['success', 'position'] || !is_array($decoded['position'] ?? null) || array_keys($decoded['position']) !== ['latitude', 'longitude', 'measured_at']) {
        throw new RuntimeException('Anonymous response fields are broader or different than the contract.');
    }
    $invalid = sharingHttpRequest($positionUrl, 'POST', ['Content-Type: application/json'], '{"token":"shr_invalid"}');
    sharingStatus($invalid, 404, 'Invalid anonymous token');
    $empty = sharingHttpRequest($positionUrl, 'POST', ['Content-Type: application/json'], json_encode(['token' => $seed['empty_token']], JSON_THROW_ON_ERROR));
    sharingStatus($empty, 404, 'Anonymous device without position');
    $beforeDeviceDeletion = sharingHttpRequest($positionUrl, 'POST', ['Content-Type: application/json'], json_encode(['token' => $seed['deleted_device_token']], JSON_THROW_ON_ERROR));
    sharingStatus($beforeDeviceDeletion, 200, 'Anonymous position before device deletion');
    $managementUrl = $base . '?route=' . rawurlencode('de/freigaben') . '&device=' . rawurlencode($seed['device_public']);
    $ownerManagement = sharingHttpRequest($managementUrl, 'GET', ['Cookie: tracking_http_test_session=' . rawurlencode($seed['owner_session'])]);
    sharingStatus($ownerManagement, 200, 'Owner share management');
    if (!str_contains($ownerManagement['body'], 'First named link') || !str_contains($ownerManagement['body'], 'Second named link')) {
        throw new RuntimeException('Multiple named links were not shown to the owner.');
    }
    $operatorManagement = sharingHttpRequest($managementUrl, 'GET', ['Cookie: tracking_http_test_session=' . rawurlencode($seed['operator_session'])]);
    sharingStatus($operatorManagement, 200, 'Operator central share management');
    if (str_contains($operatorManagement['body'], 'First named link') || str_contains($operatorManagement['body'], 'Second named link')) {
        throw new RuntimeException('Foreign device share links leaked to operator without grant.');
    }
    $sharing = new SharingService(new PdoSharingRepository($pdo, $tables), new \TrackingPlatform\Auth\AccessPolicy(new \TrackingPlatform\Auth\PdoAccessRepository($pdo, $tables)), new SystemClock(), new TokenService());
    $sharing->revokeAnonymousLink($seed['owner'], $seed['link_one_id']);
    $revoked = sharingHttpRequest($positionUrl, 'POST', ['Content-Type: application/json'], json_encode(['token' => $seed['token_one']], JSON_THROW_ON_ERROR));
    sharingStatus($revoked, 404, 'Revoked anonymous token');
    $devices = new DeviceService(new PdoDeviceRepository($pdo, $tables), new \TrackingPlatform\Auth\AccessPolicy(new \TrackingPlatform\Auth\PdoAccessRepository($pdo, $tables)), new PdoAccountStore($pdo, $tables), new DeviceDeletionService(new PdoDeviceRepository($pdo, $tables)), new LimitsConfig(10, 100), new SystemClock(), new TokenService());
    $devices->delete($seed['owner'], $seed['deleted_device_id']);
    $deletedDevice = sharingHttpRequest($positionUrl, 'POST', ['Content-Type: application/json'], json_encode(['token' => $seed['deleted_device_token']], JSON_THROW_ON_ERROR));
    sharingStatus($deletedDevice, 404, 'Deleted device anonymous token');
    $beforeAccountDeletion = sharingHttpRequest($positionUrl, 'POST', ['Content-Type: application/json'], json_encode(['token' => $seed['token_two']], JSON_THROW_ON_ERROR));
    sharingStatus($beforeAccountDeletion, 200, 'Anonymous position before account deletion');
    $accounts = new PdoAccountStore($pdo, $tables);
    $accounts->deleteUserAggregate($seed['owner']);
    $deletedAccount = sharingHttpRequest($positionUrl, 'POST', ['Content-Type: application/json'], json_encode(['token' => $seed['token_two']], JSON_THROW_ON_ERROR));
    sharingStatus($deletedAccount, 404, 'Deleted account anonymous token');
    echo json_encode(['status' => 'ok', 'public_page_status' => $publicPage['status'], 'valid_status' => $valid['status'], 'valid_fields_exact' => true, 'invalid_status' => $invalid['status'], 'empty_status' => $empty['status'], 'owner_management_status' => $ownerManagement['status'], 'operator_management_status' => $operatorManagement['status'], 'revoked_status' => $revoked['status'], 'deleted_device_status' => $deletedDevice['status'], 'deleted_account_status' => $deletedAccount['status']], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . PHP_EOL;
} catch (Throwable $error) {
    fwrite(STDERR, 'http-sharing-smoke: ' . $error->getMessage() . PHP_EOL);
    exit(1);
}
