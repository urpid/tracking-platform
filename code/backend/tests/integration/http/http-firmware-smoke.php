<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

use TrackingPlatform\Auth\AccessPolicy;
use TrackingPlatform\Auth\PdoAccessRepository;
use TrackingPlatform\Auth\PdoAccountStore;
use TrackingPlatform\Auth\PasswordService;
use TrackingPlatform\Commands\CommandService;
use TrackingPlatform\Commands\PdoCommandRepository;
use TrackingPlatform\Devices\DeviceDeletionService;
use TrackingPlatform\Devices\DeviceService;
use TrackingPlatform\Devices\PdoDeviceRepository;
use TrackingPlatform\Firmware\FirmwareService;
use TrackingPlatform\Firmware\GtfwParser;
use TrackingPlatform\Firmware\PdoFirmwareRepository;
use TrackingPlatform\Shared\Config\LimitsConfig;
use TrackingPlatform\Shared\Database\MigrationRunnerFactory;
use TrackingPlatform\Shared\Database\PdoConnectionFactory;
use TrackingPlatform\Shared\Database\TableNameResolver;
use TrackingPlatform\Shared\Http\UrlGenerator;
use TrackingPlatform\Shared\Security\TokenService;
use TrackingPlatform\Shared\Storage\ProtectedFileStore;
use TrackingPlatform\Shared\Time\SystemClock;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

/** @return array<string, string> */
function smokeArguments(): array
{
    $options = getopt('', ['base-url:', 'table-prefix:', 'storage-directory:', 'database::', 'db-host::', 'db-user::', 'db-password-env::', 'help']);
    if ($options === false) {
        throw new RuntimeException('Unable to read command-line options.');
    }
    if (array_key_exists('help', $options)) {
        echo "Usage: php tests/integration/http/http-firmware-smoke.php --base-url=URL --table-prefix=PREFIX --storage-directory=PATH\n";
        exit(0);
    }
    $baseUrl = $options['base-url'] ?? null;
    $prefix = $options['table-prefix'] ?? null;
    $storage = $options['storage-directory'] ?? null;
    if (!is_string($baseUrl) || !preg_match('~\Ahttps?://[^?]+/index\.php\z~D', $baseUrl)) {
        throw new RuntimeException('The base URL must be an absolute index.php URL without a query.');
    }
    if (!is_string($prefix) || preg_match('/\A[a-z][a-z0-9_]{0,15}\z/D', $prefix) !== 1) {
        throw new RuntimeException('The table prefix is invalid.');
    }
    $artifactRoot = realpath(getenv('TRACKING_SETUP_ARTIFACT_ROOT') ?: dirname(__DIR__, 3) . '/tests/_artifacts');
    $resolvedStorage = is_string($storage) ? realpath($storage) : false;
    if ($artifactRoot === false || $resolvedStorage === false || !str_starts_with($resolvedStorage, $artifactRoot . '/')
        || !is_dir($storage) || is_link($storage)) {
        throw new RuntimeException('The storage directory must be an existing isolated webroot directory.');
    }
    $database = $options['database'] ?? 'tracking_platform_test';
    $dbHost = $options['db-host'] ?? '127.0.0.1';
    $dbUser = $options['db-user'] ?? 'root';
    $passwordEnv = $options['db-password-env'] ?? 'TRACKING_HTTP_DB_PASSWORD';
    if (!is_string($database) || !is_string($dbHost) || !is_string($dbUser) || !is_string($passwordEnv)) {
        throw new RuntimeException('The database options are invalid.');
    }
    $password = getenv($passwordEnv);
    if (!is_string($password)) {
        throw new RuntimeException('The database password environment variable is missing.');
    }

    return [
        'base_url' => $baseUrl,
        'prefix' => $prefix,
        'storage' => realpath($storage) ?: throw new RuntimeException('The storage directory cannot be resolved.'),
        'database' => $database,
        'db_host' => $dbHost,
        'db_user' => $dbUser,
        'password' => $password,
    ];
}

/**
 * @param list<string> $headers
 * @return array{status:int, body:string, headers:list<string>}
 */
function smokeHttpRequest(string $url, string $method, array $headers = [], string $body = ''): array
{
    if ($body !== '') {
        $headers[] = 'Content-Length: ' . strlen($body);
    }
    $context = stream_context_create(['http' => [
        'method' => $method,
        'header' => implode("\r\n", $headers),
        'content' => $body,
        'ignore_errors' => true,
        'follow_location' => 0,
        'timeout' => 20,
        'protocol_version' => 1.1,
    ]]);
    $responseBody = @file_get_contents($url, false, $context);
    $responseHeaders = $http_response_header;
    if (!is_string($responseBody)) {
        throw new RuntimeException('Apache HTTP request failed.');
    }
    $status = 0;
    foreach ($responseHeaders as $header) {
        if (preg_match('/\AHTTP\/\S+\s+(\d{3})\b/', $header, $match) === 1) {
            $status = (int) $match[1];
        }
    }
    return ['status' => $status, 'body' => $responseBody, 'headers' => $responseHeaders];
}

/** @param array{status:int, body:string, headers:list<string>} $response */
function smokeStatus(array $response, int $expected, string $label): void
{
    if ($response['status'] !== $expected) {
        throw new RuntimeException($label . ' expected HTTP ' . $expected . ', got HTTP ' . $response['status'] . '.');
    }
}

/** @param array{status:int, body:string, headers:list<string>} $response */
function smokeHeader(array $response, string $name, string $expected, string $label): void
{
    foreach ($response['headers'] as $header) {
        if (str_starts_with(strtolower($header), strtolower($name) . ':')) {
            if (trim(substr($header, strlen($name) + 1)) === $expected) {
                return;
            }
            break;
        }
    }
    throw new RuntimeException($label . ' did not return the expected ' . $name . ' header.');
}

/** @return array<string, mixed> */
function smokeJson(string $body, string $label): array
{
    try {
        $value = json_decode($body, true, 16, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        throw new RuntimeException($label . ' did not return JSON.');
    }
    if (!is_array($value)) {
        throw new RuntimeException($label . ' returned a non-object JSON value.');
    }
    $result = [];
    foreach ($value as $key => $item) {
        if (!is_string($key)) {
            throw new RuntimeException($label . ' returned an invalid JSON object.');
        }
        $result[$key] = $item;
    }
    return $result;
}

function smokeUser(PdoAccountStore $accounts, PasswordService $passwords, string $label, SystemClock $clock): int
{
    $now = $clock->now();
    $email = 'apache-' . $label . '-' . bin2hex(random_bytes(5)) . '@example.test';
    $pending = $accounts->createPendingUser($email, $passwords->hash('apache smoke password 12'), 'de', $now);
    return $accounts->activateUser($pending->id, $now)->id;
}

function smokeOperator(PDO $pdo, TableNameResolver $tables, int $userId, SystemClock $clock): void
{
    $statement = $pdo->prepare('INSERT INTO ' . $tables->resolve('user_roles') . ' (user_id, role_key, granted_by_user_id, granted_at, revoked_at) VALUES (?, ?, ?, ?, NULL)');
    $statement->execute([$userId, 'operator', $userId, $clock->now()->format('Y-m-d H:i:s.v')]);
}

function smokeHardware(PDO $pdo, TableNameResolver $tables, int $deviceId, SystemClock $clock): void
{
    $date = $clock->now()->format('Y-m-d H:i:s.v');
    $statement = $pdo->prepare('INSERT INTO ' . $tables->resolve('device_hardware_state') . ' (device_id, hardware_instance, board_target, board_revision, mcu, mcu_revision, flash_bytes, psram_bytes, modem, modem_firmware, firmware_version, firmware_build, reported_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
    $statement->execute([$deviceId, 'apache-smoke-hardware', 'h707', 'rev_1', 'esp32-s3', 1, 16777216, 8388608, 'smoke-modem', 'smoke', '0.4.0', 'smoke', $date, $date]);
}

function smokePackage(string $version, string $payloadText): string
{
    $manifest = json_encode([
        'format_version' => 3, 'icu_size' => 4, 'icu_sha256' => hash('sha256', 'icu!'),
        'firmware_version' => $version,
        'board_target' => 'h707',
        'board_revision' => 'rev_1',
        'payload_size' => strlen($payloadText),
        'payload_sha256' => hash('sha256', $payloadText),
    ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    return pack('a4CCvVV', 'GTFW', 3, 0, 0, strlen($manifest), strlen($payloadText)) . $manifest . $payloadText;
}

function smokeAssignmentPublicId(PDO $pdo, TableNameResolver $tables, string $commandPublicId): string
{
    $statement = $pdo->prepare('SELECT a.public_id FROM ' . $tables->resolve('firmware_update_assignments') . ' a INNER JOIN ' . $tables->resolve('device_commands') . ' c ON c.id = a.command_id WHERE c.public_id = ?');
    $statement->execute([$commandPublicId]);
    $value = $statement->fetchColumn();
    if (!is_string($value)) {
        throw new RuntimeException('The firmware assignment was not created.');
    }
    return $value;
}

/** @return array{contact_status:int, result_status:int} */
function smokeSimulator(string $baseUrl, string $token, string $root): array
{
    $tokenPath = tempnam(sys_get_temp_dir(), 'tracking-http-device-token-');
    if ($tokenPath === false || file_put_contents($tokenPath, $token . "\n", LOCK_EX) === false) {
        throw new RuntimeException('The simulator token file could not be created.');
    }
    chmod($tokenPath, 0600);
    try {
        $command = [PHP_BINARY, $root . '/tools/diagnostics/simulated-tracker.php', '--base-url=' . $baseUrl, '--token-file=' . $tokenPath, '--mode=firmware-result'];
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root);
        if (!is_resource($process)) {
            throw new RuntimeException('The simulator process could not be started.');
        }
        $output = stream_get_contents($pipes[1]);
        $errors = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);
        if ($exitCode !== 0 || !is_string($output) || !is_string($errors)) {
            throw new RuntimeException('The simulator did not complete successfully.');
        }
        if (preg_match('/firmware-result-contact: HTTP (\d+)/', $output, $contact) !== 1 || preg_match('/command firmware_update: HTTP (\d+)/', $output, $result) !== 1) {
            throw new RuntimeException('The simulator did not complete a firmware command.');
        }
        return ['contact_status' => (int) $contact[1], 'result_status' => (int) $result[1]];
    } finally {
        @unlink($tokenPath);
    }
}

try {
    $arguments = smokeArguments();
    $root = dirname(__DIR__, 3);
    $tables = new TableNameResolver($arguments['prefix']);
    $pdo = (new PdoConnectionFactory())->connect(
        'mysql:host=' . $arguments['db_host'] . ';port=3306;dbname=' . $arguments['database'] . ';charset=utf8mb4',
        $arguments['db_user'],
        $arguments['password'],
    );
    $migrationDirectory = $root . '/source/database/migrations';
    MigrationRunnerFactory::create($pdo, $tables, $migrationDirectory)->apply();

    $clock = new SystemClock();
    $tokens = new TokenService();
    $passwords = new PasswordService(str_repeat('a', 32), false);
    $accounts = new PdoAccountStore($pdo, $tables);
    $operatorId = smokeUser($accounts, $passwords, 'operator', $clock);
    $ownerId = smokeUser($accounts, $passwords, 'owner', $clock);
    $foreignId = smokeUser($accounts, $passwords, 'foreign', $clock);
    smokeOperator($pdo, $tables, $operatorId, $clock);

    $access = new AccessPolicy(new PdoAccessRepository($pdo, $tables));
    $deviceRepository = new PdoDeviceRepository($pdo, $tables);
    $devices = new DeviceService($deviceRepository, $access, $accounts, new DeviceDeletionService($deviceRepository), new LimitsConfig(10, 100), $clock, $tokens);
    $ownerDevice = $devices->create($ownerId, $ownerId, 'Apache firmware smoke tracker');
    $foreignDevice = $devices->create($foreignId, $foreignId, 'Apache foreign tracker');
    $ownerToken = $tokens->generate('dvt_');
    $foreignToken = $tokens->generate('dvt_');
    $devices->importToken($ownerId, $ownerDevice->id, $ownerToken);
    $devices->importToken($foreignId, $foreignDevice->id, $foreignToken);
    smokeHardware($pdo, $tables, $ownerDevice->id, $clock);

    $commands = new CommandService(new PdoCommandRepository($pdo, $tables), $clock);
    $firmware = new FirmwareService(
        new PdoFirmwareRepository($pdo, $tables),
        $commands,
        $access,
        new ProtectedFileStore($arguments['storage']),
        $clock,
        new UrlGenerator(rtrim(preg_replace('~/index\.php\z~', '', $arguments['base_url']) ?? '', '/') . '/'),
    );
    $package = smokePackage('0.5.0', 'apache-network-firmware-payload');
    (new GtfwParser())->parse($package);
    $release = $firmware->upload($operatorId, 'apache-smoke.gtfw', $package);
    $firmware->publish($operatorId, $release->publicId);
    $command = $firmware->assign($ownerId, $ownerDevice->id, $release->publicId, 'wifi_only');
    $assignmentId = smokeAssignmentPublicId($pdo, $tables, $command->id);
    $foreignCommand = $commands->createManual($foreignDevice->id, $foreignId, 'set_time', ['timestamp' => '2026-10-15T00:00:00.000Z']);

    $baseUrl = $arguments['base_url'];
    $positionsUrl = $baseUrl . '?route=' . rawurlencode('api/v1/positions');
    $downloadUrl = $baseUrl . '?route=' . rawurlencode('api/v1/firmware/' . $assignmentId . '/download');
    $resultUrl = $baseUrl . '?route=' . rawurlencode('api/v1/commands/' . $foreignCommand->id . '/result');
    $positionBody = json_encode(['current_position' => null, 'items' => [['timestamp' => '2026-10-14T12:00:00.000Z', 'latitude' => 47.8561, 'longitude' => 12.3468]]], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    $ingest = smokeHttpRequest($positionsUrl, 'POST', ['Authorization: Bearer ' . $ownerToken, 'Content-Type: application/json'], $positionBody);
    smokeStatus($ingest, 200, 'Apache ingest');
    $ingestJson = smokeJson($ingest['body'], 'Apache ingest');
    $returnedCommand = $ingestJson['command'] ?? null;
    if (!is_array($returnedCommand) || ($returnedCommand['id'] ?? null) !== $command->id || ($returnedCommand['type'] ?? null) !== 'firmware_update') {
        throw new RuntimeException('Apache ingest did not return the assigned firmware command.');
    }

    $headDownload = smokeHttpRequest($downloadUrl, 'HEAD', ['Authorization: Bearer ' . $ownerToken]);
    smokeStatus($headDownload, 405, 'HEAD firmware download');
    smokeHeader($headDownload, 'Allow', 'GET', 'HEAD firmware download');
    $headStateStatement = $pdo->prepare('SELECT download_started_at FROM ' . $tables->resolve('firmware_update_assignments') . ' WHERE public_id = ?');
    $headStateStatement->execute([$assignmentId]);
    if ($headStateStatement->fetchColumn() !== null) {
        throw new RuntimeException('HEAD firmware download changed download state.');
    }

    $download = smokeHttpRequest($downloadUrl, 'GET', ['Authorization: Bearer ' . $ownerToken]);
    smokeStatus($download, 200, 'Apache firmware download');
    if (!hash_equals(hash('sha256', $package), hash('sha256', $download['body'])) || $download['body'] !== $package) {
        throw new RuntimeException('Apache firmware bytes or package hash differs from the uploaded GTFW.');
    }
    $unauthenticatedDownload = smokeHttpRequest($downloadUrl, 'GET');
    smokeStatus($unauthenticatedDownload, 401, 'Unauthenticated firmware download');
    $unknownDownload = smokeHttpRequest($downloadUrl, 'GET', ['Authorization: Bearer ' . $tokens->generate('dvt_')]);
    smokeStatus($unknownDownload, 401, 'Unknown-token firmware download');
    $foreignDownload = smokeHttpRequest($downloadUrl, 'GET', ['Authorization: Bearer ' . $foreignToken]);
    smokeStatus($foreignDownload, 404, 'Foreign-device firmware download');

    $unauthenticatedResult = smokeHttpRequest($resultUrl, 'POST', ['Content-Type: application/json'], '{"success":true}');
    smokeStatus($unauthenticatedResult, 401, 'Unauthenticated command result');
    $foreignResult = smokeHttpRequest($resultUrl, 'POST', ['Authorization: Bearer ' . $ownerToken, 'Content-Type: application/json'], '{"success":true}');
    smokeStatus($foreignResult, 404, 'Foreign command result');
    $unknownResultUrl = $baseUrl . '?route=' . rawurlencode('api/v1/commands/cmd_unknown_apache/result');
    $unknownResult = smokeHttpRequest($unknownResultUrl, 'POST', ['Authorization: Bearer ' . $ownerToken, 'Content-Type: application/json'], '{"success":true}');
    smokeStatus($unknownResult, 404, 'Unknown command result');

    $simulator = smokeSimulator($baseUrl, $ownerToken, $root);
    if ($simulator['contact_status'] !== 200 || $simulator['result_status'] !== 200) {
        throw new RuntimeException('The simulator did not receive successful Apache responses.');
    }
    $stateStatement = $pdo->prepare('SELECT installed_version, board_target, board_revision, sha256, rollback FROM ' . $tables->resolve('device_firmware_state') . ' WHERE device_id = ?');
    $stateStatement->execute([$ownerDevice->id]);
    $state = $stateStatement->fetch(PDO::FETCH_ASSOC);
    $rollback = is_int($state['rollback'] ?? null) || is_string($state['rollback'] ?? null) ? (int) $state['rollback'] : null;
    if (!is_array($state) || $state['installed_version'] !== '0.5.0' || $state['board_target'] !== 'h707' || $state['board_revision'] !== 'rev_1' || !is_string($state['sha256']) || !hash_equals(hash('sha256', 'apache-network-firmware-payload'), bin2hex($state['sha256'])) || $rollback !== 0) {
        throw new RuntimeException('The firmware state was not updated from the successful Apache result.');
    }
    $assignmentStatement = $pdo->prepare('SELECT status FROM ' . $tables->resolve('firmware_update_assignments') . ' WHERE public_id = ?');
    $assignmentStatement->execute([$assignmentId]);
    if ($assignmentStatement->fetchColumn() !== 'successful') {
        throw new RuntimeException('The firmware assignment was not completed successfully.');
    }

    $withdrawnPackage = smokePackage('0.5.1', 'apache-withdrawn-firmware-payload');
    $withdrawnRelease = $firmware->upload($operatorId, 'apache-withdrawn.gtfw', $withdrawnPackage);
    $firmware->publish($operatorId, $withdrawnRelease->publicId);
    $withdrawnCommand = $firmware->assign($ownerId, $ownerDevice->id, $withdrawnRelease->publicId, 'wifi_only');
    $withdrawnAssignment = smokeAssignmentPublicId($pdo, $tables, $withdrawnCommand->id);
    $firmware->withdraw($operatorId, $withdrawnRelease->publicId);
    $withdrawnDownloadUrl = $baseUrl . '?route=' . rawurlencode('api/v1/firmware/' . $withdrawnAssignment . '/download');
    $withdrawnDownload = smokeHttpRequest($withdrawnDownloadUrl, 'GET', ['Authorization: Bearer ' . $ownerToken]);
    smokeStatus($withdrawnDownload, 404, 'Withdrawn firmware download');

    echo json_encode([
        'status' => 'ok',
        'ingest_status' => $ingest['status'],
        'head_download_status' => $headDownload['status'],
        'head_download_state_unchanged' => true,
        'download_status' => $download['status'],
        'download_bytes' => strlen($download['body']),
        'download_package_hash_matches' => true,
        'simulator_contact_status' => $simulator['contact_status'],
        'simulator_result_status' => $simulator['result_status'],
        'firmware_assignment_status' => 'successful',
        'firmware_state_payload_hash_matches' => true,
        'unauthenticated_download_status' => $unauthenticatedDownload['status'],
        'unknown_download_status' => $unknownDownload['status'],
        'foreign_download_status' => $foreignDownload['status'],
        'unauthenticated_result_status' => $unauthenticatedResult['status'],
        'foreign_result_status' => $foreignResult['status'],
        'unknown_result_status' => $unknownResult['status'],
        'withdrawn_download_status' => $withdrawnDownload['status'],
    ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . PHP_EOL;
} catch (Throwable $error) {
    fwrite(STDERR, 'http-firmware-smoke: ' . $error->getMessage() . PHP_EOL);
    exit(1);
}
