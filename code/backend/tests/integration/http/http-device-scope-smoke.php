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
use TrackingPlatform\Shared\Database\MigrationRunnerFactory;
use TrackingPlatform\Shared\Database\PdoConnectionFactory;
use TrackingPlatform\Shared\Database\TableNameResolver;
use TrackingPlatform\Shared\Id\PublicIdGenerator;
use TrackingPlatform\Shared\Security\TokenService;
use TrackingPlatform\Shared\Time\SystemClock;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

/** @return array{server: string, seed_file: string, database_host: string} */
function scopeSmokeArguments(): array
{
    $options = getopt('', ['server-directory:', 'seed-file:', 'database-host::', 'help']);
    if ($options === false || isset($options['help'])) {
        fwrite(STDERR, "Usage: php tests/integration/http/http-device-scope-smoke.php --server-directory=DIR --seed-file=/tmp/file.json\n");
        exit(2);
    }
    $server = $options['server-directory'] ?? null;
    $seedFile = $options['seed-file'] ?? null;
    $databaseHost = $options['database-host'] ?? '127.0.0.1';
    if (!is_string($server) || !is_string($seedFile) || !is_string($databaseHost) || !str_starts_with($seedFile, '/tmp/')) {
        throw new RuntimeException('The scope smoke options are invalid.');
    }
    $artifactRoot = realpath(getenv('TRACKING_SETUP_ARTIFACT_ROOT') ?: dirname(__DIR__, 3) . '/tests/_artifacts/http');
    $resolvedServer = realpath($server);
    if ($artifactRoot === false || $resolvedServer === false || !str_starts_with($resolvedServer . '/', $artifactRoot . '/')) {
        throw new RuntimeException('The server directory must be an isolated HTTP artifact.');
    }
    return ['server' => $resolvedServer, 'seed_file' => $seedFile, 'database_host' => $databaseHost];
}

/** @return array{owner:int,reader:int,device_manager:int,account_manager:int,operator:int,foreign:int,device_public:string,foreign_device_public:string,device_type_public:string,owner_email:string,reader_email:string,device_manager_email:string,account_manager_email:string,operator_email:string,foreign_email:string,owner_session:string,reader_session:string,device_manager_session:string,account_manager_session:string,operator_session:string,foreign_session:string} */
function seedScope(PDO $pdo, TableNameResolver $tables, \TrackingPlatform\Shared\Config\RuntimeConfig $config): array
{
    $clock = new SystemClock();
    $now = $clock->now()->setTimezone(new DateTimeZone('UTC'));
    $date = $now->format('Y-m-d H:i:s.v');
    $ids = new PublicIdGenerator();
    $passwords = new PasswordService($config->security->bcryptPepper);
    $passwordHash = $passwords->hash('Scope-smoke-password-2026!');
    $accounts = new PdoAccountStore($pdo, $tables);

    $users = [];
    foreach (['owner', 'reader', 'device-manager', 'account-manager', 'operator', 'foreign'] as $label) {
        $email = 'scope-' . $label . '-' . bin2hex(random_bytes(4)) . '@example.test';
        $pending = $accounts->createPendingUser($email, $passwordHash, 'de', $now);
        $active = $accounts->activateUser($pending->id, $now);
        $accounts->addLegalConsent($active->id, 'terms', $config->legal->termsVersion, 'scope-http', $now);
        $accounts->addLegalConsent($active->id, 'privacy', $config->legal->privacyVersion, 'scope-http', $now);
        $users[$label] = ['id' => $active->id, 'email' => $email];
    }

    $pdo->prepare('INSERT INTO ' . $tables->resolve('user_roles') . ' (user_id, role_key, granted_by_user_id, granted_at, revoked_at) VALUES (?, \'operator\', ?, ?, NULL)')->execute([$users['operator']['id'], $users['operator']['id'], $date]);

    $deviceTypePublic = $ids->generate('dty_');
    $pdo->prepare('INSERT INTO ' . $tables->resolve('device_types') . ' (public_id, owner_user_id, name, description, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?)')->execute([$deviceTypePublic, $users['owner']['id'], 'Scope smoke device type', 'Owner device type catalogue fixture', $date, $date]);
    $deviceTypeId = (int) $pdo->lastInsertId();

    $devicePublic = $ids->generate('dev_');
    $pdo->prepare('INSERT INTO ' . $tables->resolve('devices') . ' (public_id, owner_user_id, device_type_id, name, description, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?)')->execute([$devicePublic, $users['owner']['id'], $deviceTypeId, 'Scope owner tracker', 'Owner device used by the scope smoke.', $date, $date]);
    $deviceId = (int) $pdo->lastInsertId();
    $foreignDevicePublic = $ids->generate('dev_');
    $pdo->prepare('INSERT INTO ' . $tables->resolve('devices') . ' (public_id, owner_user_id, device_type_id, name, description, created_at, updated_at) VALUES (?, ?, NULL, ?, ?, ?, ?)')->execute([$foreignDevicePublic, $users['foreign']['id'], 'Scope foreign tracker', 'Foreign device must remain inaccessible.', $date, $date]);

    $grant = $pdo->prepare('INSERT INTO ' . $tables->resolve('device_access_grants') . ' (owner_user_id, grantee_user_id, scope_kind, device_id, permission, created_at, revoked_at, revoked_by_user_id) VALUES (?, ?, ?, ?, ?, ?, NULL, NULL)');
    $grant->execute([$users['owner']['id'], $users['reader']['id'], 'device', $deviceId, 'read', $date]);
    $grant->execute([$users['owner']['id'], $users['device-manager']['id'], 'device', $deviceId, 'manage', $date]);
    $grant->execute([$users['owner']['id'], $users['account-manager']['id'], 'account', null, 'manage', $date]);

    $tokens = new TokenService();
    $cookiePathValue = parse_url($config->app->baseUrl, PHP_URL_PATH);
    $cookiePath = is_string($cookiePathValue) && $cookiePathValue !== '' ? $cookiePathValue : '/';
    $sessions = new SessionService(
        new PdoSessionStore($pdo, $tables),
        $clock,
        $config->session,
        $tokens,
        hash_hmac('sha256', 'TrackingPlatform:activity-key:v1', $config->security->bcryptPepper, true),
        userStatus: $accounts,
        cookiePath: $cookiePath,
    );

    return [
        'owner' => $users['owner']['id'],
        'reader' => $users['reader']['id'],
        'device_manager' => $users['device-manager']['id'],
        'account_manager' => $users['account-manager']['id'],
        'operator' => $users['operator']['id'],
        'foreign' => $users['foreign']['id'],
        'device_public' => $devicePublic,
        'foreign_device_public' => $foreignDevicePublic,
        'device_type_public' => $deviceTypePublic,
        'owner_email' => $users['owner']['email'],
        'reader_email' => $users['reader']['email'],
        'device_manager_email' => $users['device-manager']['email'],
        'account_manager_email' => $users['account-manager']['email'],
        'operator_email' => $users['operator']['email'],
        'foreign_email' => $users['foreign']['email'],
        'owner_session' => $sessions->create($users['owner']['id'])->token,
        'reader_session' => $sessions->create($users['reader']['id'])->token,
        'device_manager_session' => $sessions->create($users['device-manager']['id'])->token,
        'account_manager_session' => $sessions->create($users['account-manager']['id'])->token,
        'operator_session' => $sessions->create($users['operator']['id'])->token,
        'foreign_session' => $sessions->create($users['foreign']['id'])->token,
    ];
}

try {
    $arguments = scopeSmokeArguments();
    $config = (new \TrackingPlatform\Shared\Config\RuntimeConfigLoader())->load($arguments['server'] . '/config/runtime.php', 'development');
    if (!str_ends_with($config->database->name, '_test') || preg_match('/\A[a-z][a-z0-9_]{0,15}\z/D', $config->database->tablePrefix) !== 1) {
        throw new RuntimeException('The isolated runtime database configuration is invalid.');
    }
    $pdo = (new PdoConnectionFactory())->connect('mysql:host=' . $arguments['database_host'] . ';port=' . $config->database->port . ';dbname=' . $config->database->name . ';charset=' . $config->database->charset, $config->database->user, $config->database->password);
    $tables = new TableNameResolver($config->database->tablePrefix);
    MigrationRunnerFactory::create($pdo, $tables, $arguments['server'] . '/database/migrations')->apply();
    $seed = seedScope($pdo, $tables, $config);
    if (file_put_contents($arguments['seed_file'], json_encode($seed, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), LOCK_EX) === false) {
        throw new RuntimeException('The scope seed file could not be written.');
    }
    chmod($arguments['seed_file'], 0600);
    echo json_encode(['status' => 'seeded'], JSON_THROW_ON_ERROR) . PHP_EOL;
} catch (Throwable $error) {
    fwrite(STDERR, 'http-device-scope-smoke: ' . $error->getMessage() . PHP_EOL);
    exit(1);
}
