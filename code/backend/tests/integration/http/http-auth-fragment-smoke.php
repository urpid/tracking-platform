<?php

declare(strict_types=1);

require_once dirname(__DIR__, 4) . '/shared/tests/support/test_database_host.php';

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

use TrackingPlatform\Auth\PdoAccountStore;
use TrackingPlatform\Auth\PasswordService;
use TrackingPlatform\Shared\Config\RuntimeConfigLoader;
use TrackingPlatform\Shared\Database\MigrationRunnerFactory;
use TrackingPlatform\Shared\Database\PdoConnectionFactory;
use TrackingPlatform\Shared\Database\TableNameResolver;
use TrackingPlatform\Shared\Security\TokenService;
use TrackingPlatform\Shared\Time\SystemClock;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

/** @return array{server: string, seed_file: string, check_state: string|null} */
function authFragmentArguments(): array
{
    $options = getopt('', ['server-directory:', 'seed-file:', 'check-state::', 'help']);
    if ($options === false || isset($options['help'])) {
        fwrite(STDERR, "Usage: php tests/integration/http/http-auth-fragment-smoke.php --server-directory=DIR --seed-file=/tmp/file.json [--check-state=pending|verified]\n");
        exit(2);
    }
    $server = $options['server-directory'] ?? null;
    $seedFile = $options['seed-file'] ?? null;
    $checkState = $options['check-state'] ?? null;
    if (!is_string($server) || !is_string($seedFile) || !str_starts_with($seedFile, '/tmp/') || ($checkState !== null && (!is_string($checkState) || !in_array($checkState, ['pending', 'verified'], true)))) {
        throw new RuntimeException('The auth fragment smoke options are invalid.');
    }
    $artifactRoot = realpath(getenv('TRACKING_SETUP_ARTIFACT_ROOT') ?: dirname(__DIR__, 3) . '/tests/_artifacts/http');
    $resolvedServer = realpath($server);
    if ($artifactRoot === false || $resolvedServer === false || !str_starts_with($resolvedServer . '/', $artifactRoot . '/')) {
        throw new RuntimeException('The server directory must be an isolated HTTP artifact.');
    }

    return ['server' => $resolvedServer, 'seed_file' => $seedFile, 'check_state' => $checkState];
}

/** @return array{user_id:int, email:string, token:string} */
function readAuthFragmentSeed(string $seedFile): array
{
    $source = file_get_contents($seedFile);
    if (!is_string($source)) {
        throw new RuntimeException('The auth fragment seed file could not be read.');
    }
    $seed = json_decode($source, true, 8, JSON_THROW_ON_ERROR);
    if (!is_array($seed) || !is_int($seed['user_id'] ?? null) || !is_string($seed['email'] ?? null) || !is_string($seed['token'] ?? null)) {
        throw new RuntimeException('The auth fragment seed file is invalid.');
    }

    return ['user_id' => $seed['user_id'], 'email' => $seed['email'], 'token' => $seed['token']];
}

/** @return array{user_id:int, email:string, token:string} */
function seedAuthFragment(PDO $pdo, TableNameResolver $tables, \TrackingPlatform\Shared\Config\RuntimeConfig $config): array
{
    $now = (new SystemClock())->now();
    $email = 'fragment-smoke-' . bin2hex(random_bytes(4)) . '@example.test';
    $passwords = new PasswordService($config->security->bcryptPepper);
    $accounts = new PdoAccountStore($pdo, $tables);
    $user = $accounts->createPendingUser($email, $passwords->hash('Fragment-smoke-password-2026!'), 'de', $now);
    $token = (new TokenService())->generate('emv_');
    $accounts->saveActionToken('email_verification', $user->id, (new TokenService())->hash($token), null, $now, $now->modify('+1 hour'));

    return ['user_id' => $user->id, 'email' => $email, 'token' => $token];
}

/** @param array{user_id: int, email: string, token: string} $seed */
function assertAuthFragmentState(PDO $pdo, TableNameResolver $tables, array $seed, string $expected): void
{
    $userStatement = $pdo->prepare('SELECT status, email_verified_at FROM ' . $tables->resolve('users') . ' WHERE id = ? LIMIT 1');
    $userStatement->execute([$seed['user_id']]);
    $user = $userStatement->fetch(PDO::FETCH_ASSOC);
    $tokenStatement = $pdo->prepare('SELECT used_at, invalidated_at FROM ' . $tables->resolve('user_email_verification_tokens') . ' WHERE user_id = ? AND token_hash = ? LIMIT 1');
    $tokenStatement->execute([$seed['user_id'], (new TokenService())->hash($seed['token'])]);
    $token = $tokenStatement->fetch(PDO::FETCH_ASSOC);
    if (!is_array($user) || !is_array($token)) {
        throw new RuntimeException('The auth fragment state is incomplete.');
    }
    if ($expected === 'pending' && ($user['status'] !== 'pending_verification' || $user['email_verified_at'] !== null || $token['used_at'] !== null || $token['invalidated_at'] !== null)) {
        throw new RuntimeException('The pending auth fragment state changed unexpectedly.');
    }
    if ($expected === 'verified' && ($user['status'] !== 'active' || $user['email_verified_at'] === null || $token['used_at'] === null || $token['invalidated_at'] !== null)) {
        throw new RuntimeException('The verified auth fragment state is invalid.');
    }
}

try {
    $arguments = authFragmentArguments();
    $config = (new RuntimeConfigLoader())->load($arguments['server'] . '/config/runtime.php', 'development');
    if (!str_ends_with($config->database->name, '_test') || preg_match('/\A[a-z][a-z0-9_]{0,15}\z/D', $config->database->tablePrefix) !== 1) {
        throw new RuntimeException('The isolated runtime database configuration is invalid.');
    }
    $pdo = (new PdoConnectionFactory())->connect('mysql:host=' . trackingTestDatabaseHost() . ';port=' . $config->database->port . ';dbname=' . $config->database->name . ';charset=' . $config->database->charset, $config->database->user, $config->database->password);
    $tables = new TableNameResolver($config->database->tablePrefix);
    MigrationRunnerFactory::create($pdo, $tables, $arguments['server'] . '/database/migrations')->apply();
    if ($arguments['check_state'] !== null) {
        assertAuthFragmentState($pdo, $tables, readAuthFragmentSeed($arguments['seed_file']), $arguments['check_state']);
        echo json_encode(['status' => 'state_ok', 'state' => $arguments['check_state']], JSON_THROW_ON_ERROR) . PHP_EOL;
        exit(0);
    }
    $seed = seedAuthFragment($pdo, $tables, $config);
    if (file_put_contents($arguments['seed_file'], json_encode($seed, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), LOCK_EX) === false) {
        throw new RuntimeException('The auth fragment seed file could not be written.');
    }
    chmod($arguments['seed_file'], 0600);
    echo json_encode(['status' => 'seeded'], JSON_THROW_ON_ERROR) . PHP_EOL;
} catch (Throwable $error) {
    fwrite(STDERR, 'http-auth-fragment-smoke: ' . $error->getMessage() . PHP_EOL);
    exit(1);
}
