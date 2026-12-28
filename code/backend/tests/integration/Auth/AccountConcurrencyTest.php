<?php

declare(strict_types=1);

namespace TrackingPlatform\Tests\Integration\Auth;

use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PDO;
use TrackingPlatform\Auth\AccessPolicy;
use TrackingPlatform\Auth\AccountService;
use TrackingPlatform\Auth\Mailer;
use TrackingPlatform\Auth\PdoAccessRepository;
use TrackingPlatform\Auth\PdoAccountStore;
use TrackingPlatform\Auth\PdoSessionStore;
use TrackingPlatform\Auth\PasswordService;
use TrackingPlatform\Auth\SessionService;
use TrackingPlatform\Commands\PdoCommandRepository;
use TrackingPlatform\Devices\DeviceDeletionService;
use TrackingPlatform\Devices\DeviceService;
use TrackingPlatform\Devices\PdoDeviceRepository;
use TrackingPlatform\Positions\IngestException;
use TrackingPlatform\Positions\IngestService;
use TrackingPlatform\Positions\PdoPositionRepository;
use TrackingPlatform\Sharing\PdoSharingRepository;
use TrackingPlatform\Sharing\SharingException;
use TrackingPlatform\Sharing\SharingService;
use TrackingPlatform\Shared\Config\LimitsConfig;
use TrackingPlatform\Shared\Config\LegalConfig;
use TrackingPlatform\Shared\Config\SessionConfig;
use TrackingPlatform\Shared\Database\MigrationCatalog;
use TrackingPlatform\Shared\Database\MigrationRunner;
use TrackingPlatform\Shared\Database\NullSchemaPreflight;
use TrackingPlatform\Shared\Database\PdoConnectionFactory;
use TrackingPlatform\Shared\Database\ProtectedMigrationSourceReader;
use TrackingPlatform\Shared\Database\SchemaMigrationsRepository;
use TrackingPlatform\Shared\Database\SqlScriptParser;
use TrackingPlatform\Shared\Database\TableNameResolver;
use TrackingPlatform\Shared\Security\TokenService;
use TrackingPlatform\Shared\Storage\ProtectedFileStore;
use TrackingPlatform\Shared\Time\SystemClock;
use TrackingPlatform\Tests\Support\DatabaseTestCase;

final class AccountConcurrencyTest extends DatabaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $directory = dirname(__DIR__, 3) . '/source/database/migrations';
        $store = new ProtectedFileStore($directory);
        $catalog = new MigrationCatalog($directory, new ProtectedMigrationSourceReader($store));
        (new MigrationRunner($this->pdo, $catalog, $this->tables, new SchemaMigrationsRepository($this->tables), new SqlScriptParser(), new NullSchemaPreflight()))->apply();
    }

    public function testConcurrentSuspensionsCannotRemoveEveryActiveOperator(): void
    {
        if (!function_exists('pcntl_fork')) {
            self::markTestSkipped('pcntl is required for the concurrent transaction test.');
        }

        $passwords = new PasswordService(str_repeat('p', 32), false);
        $accounts = new PdoAccountStore($this->pdo, $this->tables);
        $now = new DateTimeImmutable('2026-10-15 12:00:00.000', new DateTimeZone('UTC'));
        $first = $this->createOperator($accounts, $passwords, 'parallel-one@example.test', $now);
        $second = $this->createOperator($accounts, $passwords, 'parallel-two@example.test', $now);
        $config = require dirname(__DIR__, 2) . '/fixtures/config/database.php';
        if (!is_array($config) || !is_string($config['dsn'] ?? null) || !is_string($config['user'] ?? null) || !is_string($config['password'] ?? null)) {
            throw new \RuntimeException('Invalid database fixture.');
        }

        $resultFiles = [tempnam(sys_get_temp_dir(), 'tracking-concurrency-'), tempnam(sys_get_temp_dir(), 'tracking-concurrency-')];
        if (!is_string($resultFiles[0]) || !is_string($resultFiles[1])) {
            throw new \RuntimeException('Could not create concurrency result files.');
        }
        $jobs = [[$first, $second, $resultFiles[0]], [$second, $first, $resultFiles[1]]];
        $children = [];
        foreach ($jobs as [$actor, $target, $resultFile]) {
            $pid = pcntl_fork();
            if ($pid === -1) {
                throw new \RuntimeException('Could not fork concurrency worker.');
            }
            if ($pid === 0) {
                try {
                    $pdo = (new PdoConnectionFactory())->connect($config['dsn'], $config['user'], $config['password']);
                    $tables = $this->tables;
                    $clock = new SystemClock();
                    $store = new PdoAccountStore($pdo, $tables);
                    $sessions = new SessionService(new PdoSessionStore($pdo, $tables), $clock, new SessionConfig('parallel_session', true, true, 'Lax', 43200, 2592000), new TokenService(), str_repeat('k', 32), userStatus: $store);
                    $service = new AccountService($store, new PasswordService(str_repeat('p', 32), false), $sessions, new AccessPolicy(new PdoAccessRepository($pdo, $tables)), $clock, new TokenService(), new NullConcurrencyMailer(), new LegalConfig('terms-v1', 'privacy-v1'), 'https://example.test/tracking');
                    $service->suspendUser($actor, $target, 'parallel-test');
                    file_put_contents($resultFile, 'success');
                    exit(0);
                } catch (\Throwable $error) {
                    file_put_contents($resultFile, 'error:' . $error::class . ':' . $error->getMessage());
                    exit(0);
                }
            }
            $children[] = $pid;
        }
        foreach ($children as $child) {
            $status = 0;
            pcntl_waitpid($child, $status);
            if (!is_int($status)) {
                throw new \RuntimeException('Invalid child status.');
            }
            self::assertTrue(pcntl_wifexited($status));
        }

        $this->pdo = (new PdoConnectionFactory())->connect($config['dsn'], $config['user'], $config['password']);
        $activeQuery = $this->pdo->query(
            'SELECT COUNT(DISTINCT r.user_id) FROM ' . $this->tables->resolve('user_roles') . ' r INNER JOIN ' . $this->tables->resolve('users') . ' u ON u.id = r.user_id'
            . " WHERE r.role_key = 'operator' AND r.revoked_at IS NULL AND u.status = 'active' AND u.suspended_at IS NULL",
        );
        if ($activeQuery === false) {
            throw new \RuntimeException('Could not read active operators.');
        }
        $activeOperators = (int) $activeQuery->fetchColumn();
        self::assertGreaterThanOrEqual(1, $activeOperators);
        $results = array_map(static fn(string $file): string => (string) file_get_contents($file), $resultFiles);
        self::assertCount(1, array_filter($results, static fn(string $result): bool => $result === 'success'));
        foreach ($resultFiles as $file) {
            unlink($file);
        }
    }

    public function testConcurrentFailedLoginsAccumulateInsteadOfLosingAnUpdate(): void
    {
        if (!function_exists('pcntl_fork')) {
            self::markTestSkipped('pcntl is required for the concurrent transaction test.');
        }
        $config = require dirname(__DIR__, 2) . '/fixtures/config/database.php';
        if (!is_array($config) || !is_string($config['dsn'] ?? null) || !is_string($config['user'] ?? null) || !is_string($config['password'] ?? null)) {
            throw new \RuntimeException('Invalid database fixture.');
        }
        $now = new DateTimeImmutable('2026-10-15 12:00:00.000', new DateTimeZone('UTC'));
        $passwords = new PasswordService(str_repeat('p', 32), false);
        $accounts = new PdoAccountStore($this->pdo, $this->tables);
        $user = $accounts->createPendingUser('parallel-login@example.test', $passwords->hash('parallel password 12'), 'de', $now);
        $accounts->activateUser($user->id, $now);
        $rateLimits = $this->tables->resolve('rate_limit_buckets');
        $bucket = $this->pdo->prepare('INSERT INTO ' . $rateLimits . ' (bucket_class, scope_hash, token_balance, capacity, refill_per_second, last_refilled_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?)');
        foreach (['192.0.2.55', '192.0.2.56'] as $address) {
            foreach ([['login_attempts_ip', $address], ['login_attempts_email_ip', "parallel-login@example.test\0" . $address]] as [$class, $scope]) {
                $bucket->execute([$class, hash('sha256', $scope, true), 30, 30, 0.5, $now->format('Y-m-d H:i:s.v'), $now->format('Y-m-d H:i:s.v')]);
            }
        }
        $resultFiles = [tempnam(sys_get_temp_dir(), 'tracking-login-'), tempnam(sys_get_temp_dir(), 'tracking-login-')];
        if (!is_string($resultFiles[0]) || !is_string($resultFiles[1])) {
            throw new \RuntimeException('Could not create login result files.');
        }
        $children = [];
        foreach ($resultFiles as $index => $resultFile) {
            $pid = pcntl_fork();
            if ($pid === -1) {
                throw new \RuntimeException('Could not fork login worker.');
            }
            if ($pid === 0) {
                try {
                    $pdo = (new PdoConnectionFactory())->connect($config['dsn'], $config['user'], $config['password']);
                    $service = $this->accountService($pdo, $this->tables);
                    $result = $service->login('parallel-login@example.test', 'wrong password 12', '192.0.2.' . (55 + $index));
                    file_put_contents($resultFile, ($result['success'] ?? true) === false ? 'failure' : 'unexpected');
                    exit(0);
                } catch (\Throwable $error) {
                    file_put_contents($resultFile, 'error:' . $error::class . ':' . $error->getMessage());
                    exit(0);
                }
            }
            $children[] = $pid;
        }
        foreach ($children as $child) {
            $status = 0;
            pcntl_waitpid($child, $status);
            if (!is_int($status)) {
                throw new \RuntimeException('Invalid child status.');
            }
            self::assertTrue(pcntl_wifexited($status));
        }
        $this->pdo = (new PdoConnectionFactory())->connect($config['dsn'], $config['user'], $config['password']);
        $statement = $this->pdo->prepare('SELECT login_failed_count FROM ' . $this->tables->resolve('users') . ' WHERE email = ?');
        $statement->execute(['parallel-login@example.test']);
        self::assertSame(2, (int) $statement->fetchColumn());
        $results = array_map(static fn(string $file): string => (string) file_get_contents($file), $resultFiles);
        self::assertSame(['failure', 'failure'], $results);
        foreach ($resultFiles as $file) {
            unlink($file);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function freshBucketOperations(): iterable
    {
        yield 'login' => ['login'];
        yield 'command result' => ['command'];
        yield 'independent devices' => ['position'];
    }

    #[DataProvider('freshBucketOperations')]
    public function testConcurrentFirstRequestsCanCreateTheirRateBucket(string $operation): void
    {
        if (!function_exists('pcntl_fork')) {
            self::markTestSkipped('pcntl is required for the fresh bucket concurrency test.');
        }
        $config = require dirname(__DIR__, 2) . '/fixtures/config/database.php';
        if (!is_array($config) || !is_string($config['dsn'] ?? null) || !is_string($config['user'] ?? null) || !is_string($config['password'] ?? null)) {
            throw new \RuntimeException('Invalid database fixture.');
        }
        $barrier = sys_get_temp_dir() . '/tracking-fresh-bucket-' . bin2hex(random_bytes(8));
        $children = [];
        $now = new DateTimeImmutable('2026-10-15T12:00:00.000Z');
        $deviceTokens = [];
        if ($operation === 'position') {
            $accounts = new PdoAccountStore($this->pdo, $this->tables);
            $devices = new PdoDeviceRepository($this->pdo, $this->tables);
            $tokens = new TokenService();
            for ($index = 0; $index < 8; ++$index) {
                $owner = $accounts->activateUser($accounts->createPendingUser('fresh-bucket-' . $index . '@example.test', 'unused hash', 'de', $now)->id, $now)->id;
                $device = $devices->insert($owner, null, 'Fresh bucket device', null, $now);
                $token = $tokens->generate('dvt_');
                $devices->insertToken($device->id, 1, $tokens->prefix($token), $tokens->hash($token), $now);
                $deviceTokens[] = $token;
            }
        }
        for ($index = 0; $index < 8; ++$index) {
            $pid = pcntl_fork();
            if ($pid === -1) {
                throw new \RuntimeException('Could not fork fresh bucket worker.');
            }
            if ($pid === 0) {
                try {
                    $pdo = (new PdoConnectionFactory())->connect($config['dsn'], $config['user'], $config['password']);
                    touch($barrier . '.ready.' . $index);
                    $deadline = microtime(true) + 15;
                    while (!is_file($barrier) && microtime(true) < $deadline) {
                        usleep(1000);
                    }
                    if (!is_file($barrier)) {
                        throw new \RuntimeException('Fresh bucket start barrier timed out.');
                    }
                    if ($operation === 'login') {
                        $allowed = (new PdoAccountStore($pdo, $this->tables))->checkAndRecordLogin('fresh-bucket@example.test', '192.0.2.93', $now);
                    } elseif ($operation === 'position') {
                        $allowed = (new IngestService(new PdoPositionRepository($pdo, $this->tables)))->ingest($deviceTokens[$index], self::positionBatch('[{"timestamp":"2026-10-15T12:00:00.000Z","latitude":47,"longitude":12}]'), $now)->status === 200;
                    } else {
                        $repository = new PdoCommandRepository($pdo, $this->tables);
                        $allowed = $repository->transaction(fn(): ?int => $repository->consumeResultRateLimit(hash('sha256', 'fresh-command-token', true), $now)) === null;
                    }
                    file_put_contents($barrier . '.result.' . $index, $allowed ? 'allowed' : 'rejected');
                } catch (\Throwable $error) {
                    file_put_contents($barrier . '.result.' . $index, $error::class . ':' . $error->getMessage() . ' at ' . $error->getFile() . ':' . $error->getLine());
                }
                exit(0);
            }
            $children[] = $pid;
        }
        try {
            $deadline = microtime(true) + 15;
            while (count(glob($barrier . '.ready.*') ?: []) < 8 && microtime(true) < $deadline) {
                usleep(1000);
            }
            self::assertCount(8, glob($barrier . '.ready.*') ?: []);
            touch($barrier);
            foreach ($children as $pid) {
                pcntl_waitpid($pid, $status);
            }
            $results = [];
            for ($index = 0; $index < 8; ++$index) {
                $results[] = file_get_contents($barrier . '.result.' . $index);
            }
        } finally {
            touch($barrier);
            foreach ($children as $pid) {
                pcntl_waitpid($pid, $status);
            }
            foreach (glob($barrier . '*') ?: [] as $file) {
                unlink($file);
            }
            $this->pdo = (new PdoConnectionFactory())->connect($config['dsn'], $config['user'], $config['password']);
        }
        self::assertSame(array_fill(0, 8, 'allowed'), $results);
        $class = match ($operation) {
            'login' => 'login_attempts_ip',
            'command' => 'command_results_device',
            'position' => 'positions_device',
            default => self::fail('Unknown rate bucket test operation.'),
        };
        $statement = $this->pdo->prepare('SELECT SUM(token_balance) FROM ' . $this->tables->resolve('rate_limit_buckets') . ' WHERE bucket_class = ?');
        $statement->execute([$class]);
        self::assertSame(match ($operation) {
            'login' => 22.0,
            'command' => 2.0,
            'position' => 472.0,
        }, (float) $statement->fetchColumn());
    }

    /** @return iterable<string, array{string, string}> */
    public static function concurrentCredentialChanges(): iterable
    {
        yield 'password replaced before login' => ['password', 'login'];
        yield 'temporary login lock' => ['login_lock', 'login'];
        yield 'password replaced before account deletion' => ['password', 'delete'];
    }

    #[DataProvider('concurrentCredentialChanges')]
    public function testCredentialsAreRecheckedAfterConcurrentAccountChange(string $change, string $operation): void
    {
        if (!function_exists('pcntl_fork')) {
            self::markTestSkipped('pcntl is required for the concurrent transaction test.');
        }
        $config = require dirname(__DIR__, 2) . '/fixtures/config/database.php';
        if (!is_array($config) || !is_string($config['dsn'] ?? null) || !is_string($config['user'] ?? null) || !is_string($config['password'] ?? null)) {
            throw new \RuntimeException('Invalid database fixture.');
        }
        $passwords = new PasswordService(str_repeat('p', 32), false);
        $accounts = new PdoAccountStore($this->pdo, $this->tables);
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $user = $accounts->createPendingUser('password-race@example.test', $passwords->hash('old synthetic password 12'), 'de', $now);
        $accounts->activateUser($user->id, $now);
        $device = null;
        $resultFile = tempnam(sys_get_temp_dir(), 'tracking-password-race-');
        self::assertIsString($resultFile);
        $this->pdo->beginTransaction();
        $accounts->lockUserForUpdate($user->id);
        $pid = pcntl_fork();
        if ($pid === -1) {
            $this->pdo->rollBack();
            unlink($resultFile);
            throw new \RuntimeException('Could not fork login worker.');
        }
        if ($pid === 0) {
            try {
                $pdo = (new PdoConnectionFactory())->connect($config['dsn'], $config['user'], $config['password']);
                $clock = new SystemClock();
                $store = new PdoAccountStore($pdo, $this->tables);
                $tokens = new TokenService();
                $sessions = new SessionService(new PdoSessionStore($pdo, $this->tables), $clock, new SessionConfig('race_session', true, true, 'Lax', 43200, 2592000), $tokens, str_repeat('k', 32), userStatus: $store);
                $service = new AccountService($store, $passwords, $sessions, new AccessPolicy(new PdoAccessRepository($pdo, $this->tables)), $clock, $tokens, new NullConcurrencyMailer(), new LegalConfig('terms-v1', 'privacy-v1'), 'https://example.test/tracking');
                if ($operation === 'delete') {
                    $service->deleteOwnAccount($user->id, 'old synthetic password 12');
                    file_put_contents($resultFile, 'success');
                } else {
                    $result = $service->login($user->email, 'old synthetic password 12', '192.0.2.70');
                    file_put_contents($resultFile, ($result['success'] ?? false) ? 'success' : 'rejected');
                }
            } catch (\TrackingPlatform\Auth\AuthException $error) {
                file_put_contents($resultFile, in_array($error->reason, ['login_failed', 'reauthentication_required'], true) ? 'rejected' : 'unexpected_auth_failure');
            } catch (\Throwable $error) {
                file_put_contents($resultFile, $error::class);
            }
            $deadline = microtime(true) + 30;
            while (!is_file($resultFile . '.release') && microtime(true) < $deadline) {
                usleep(1000);
            }
            exit(0);
        }

        try {
            $waiting = false;
            $deadline = microtime(true) + 15;
            do {
                $processes = $this->pdo->query('SELECT INFO FROM information_schema.PROCESSLIST WHERE ID <> CONNECTION_ID()');
                self::assertNotFalse($processes);
                foreach ($processes->fetchAll(PDO::FETCH_COLUMN) as $query) {
                    if (is_string($query) && str_contains($query, $this->tables->prefix()) && str_contains($query, 'FOR UPDATE')
                        && (str_contains($query, $this->tables->resolve('users')) || str_contains($query, $this->tables->resolve('devices')) || str_contains($query, $this->tables->resolve('device_tokens')))) {
                        $waiting = true;
                        break;
                    }
                }
                if (!$waiting) {
                    usleep(10000);
                }
            } while (!$waiting && microtime(true) < $deadline);
            self::assertTrue($waiting, 'The operation must reach the user lock after its initial password check.');
            if ($change === 'password') {
                $accounts->updatePassword($user->id, $passwords->hash('new synthetic password 12'), $now);
                (new PdoSessionStore($this->pdo, $this->tables))->revokeAllSessions($user->id, 'password_reset', $now);
            } else {
                $accounts->recordLoginFailure($user->id, $now, 10, $now->modify('+15 minutes'));
            }
            $this->pdo->commit();
        } finally {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            touch($resultFile . '.release');
            $status = 0;
            pcntl_waitpid($pid, $status);
            $result = file_get_contents($resultFile);
            unlink($resultFile);
            unlink($resultFile . '.release');
            // The forked child also inherited the original PDO handle; reconnect after it exits.
            $this->pdo = (new PdoConnectionFactory())->connect($config['dsn'], $config['user'], $config['password']);
        }
        self::assertSame('rejected', $result);
        self::assertNotNull((new PdoAccountStore($this->pdo, $this->tables))->findUserById($user->id));
        if ($device !== null) {
            self::assertNotNull((new PdoDeviceRepository($this->pdo, $this->tables))->findById($device->id));
            $tokenStates = $this->pdo->query('SELECT status FROM ' . $this->tables->resolve('device_tokens') . ' WHERE device_id = ' . $device->id);
            self::assertNotFalse($tokenStates);
            self::assertSame(['active'], $tokenStates->fetchAll(PDO::FETCH_COLUMN));
        }
        $sessions = $this->pdo->query('SELECT COUNT(*) FROM ' . $this->tables->resolve('user_sessions') . ' WHERE revoked_at IS NULL');
        self::assertNotFalse($sessions);
        self::assertSame(0, (int) $sessions->fetchColumn());
    }

    /** @return iterable<string, array{string}> */
    public static function actionTokenKinds(): iterable
    {
        yield 'verification' => ['email_verification'];
        yield 'password reset' => ['password_reset'];
        yield 'email change' => ['email_change'];
    }

    #[DataProvider('actionTokenKinds')]
    public function testConcurrentTokenInvalidationDoesNotDeadlockWithConfirmation(string $kind): void
    {
        if (!function_exists('pcntl_fork')) {
            self::markTestSkipped('pcntl is required for the concurrent transaction test.');
        }
        $config = require dirname(__DIR__, 2) . '/fixtures/config/database.php';
        if (!is_array($config) || !is_string($config['dsn'] ?? null) || !is_string($config['user'] ?? null) || !is_string($config['password'] ?? null)) {
            throw new \RuntimeException('Invalid database fixture.');
        }
        $accounts = new PdoAccountStore($this->pdo, $this->tables);
        $now = (new SystemClock())->now();
        $user = $accounts->createPendingUser('token-lock@example.test', 'unused hash', 'de', $now);
        if ($kind !== 'email_verification') {
            $accounts->activateUser($user->id, $now);
        }
        $token = (new TokenService())->generate('rst_');
        $accounts->saveActionToken($kind, $user->id, hash('sha256', $token, true), $kind === 'email_change' ? 'new-token-lock@example.test' : null, $now, $now->modify('+1 hour'));
        $resultFile = tempnam(sys_get_temp_dir(), 'tracking-token-lock-');
        self::assertIsString($resultFile);
        $this->pdo->beginTransaction();
        $accounts->lockUserForUpdate($user->id);
        $pid = pcntl_fork();
        if ($pid === -1) {
            $this->pdo->rollBack();
            unlink($resultFile);
            throw new \RuntimeException('Could not fork token confirmation worker.');
        }
        if ($pid === 0) {
            try {
                $pdo = (new PdoConnectionFactory())->connect($config['dsn'], $config['user'], $config['password']);
                $service = $this->accountService($pdo, $this->tables);
                match ($kind) {
                    'email_verification' => $service->verifyEmail($token),
                    'password_reset' => $service->resetPassword($token, 'replacement password 12', 'replacement password 12'),
                    'email_change' => $service->confirmEmailChange($token),
                };
                file_put_contents($resultFile, 'confirmed');
            } catch (\TrackingPlatform\Auth\AuthException $error) {
                file_put_contents($resultFile, $error->reason);
            } catch (\Throwable $error) {
                file_put_contents($resultFile, $error::class . ':' . $error->getMessage());
            }
            $deadline = microtime(true) + 30;
            while (!is_file($resultFile . '.release') && microtime(true) < $deadline) {
                usleep(1000);
            }
            exit(0);
        }
        try {
            $waiting = false;
            $deadline = microtime(true) + 15;
            do {
                $query = $this->pdo->query('SELECT INFO FROM information_schema.PROCESSLIST WHERE ID <> CONNECTION_ID()');
                if ($query === false) {
                    throw new \RuntimeException('Could not inspect the pending confirmation.');
                }
                foreach ($query->fetchAll(PDO::FETCH_COLUMN) as $sql) {
                    if (is_string($sql) && str_contains($sql, $this->tables->resolve('users'))) {
                        $waiting = true;
                        break;
                    }
                }
                if (!$waiting) {
                    usleep(10000);
                }
            } while (!$waiting && microtime(true) < $deadline);
            self::assertTrue($waiting, 'The confirmation must wait on the account held by the invalidation transaction.');
            $accounts->invalidateOpenActionTokens($kind, $user->id, $now);
            $this->pdo->commit();
        } finally {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            touch($resultFile . '.release');
            $status = 0;
            pcntl_waitpid($pid, $status);
            $result = file_get_contents($resultFile);
            unlink($resultFile);
            unlink($resultFile . '.release');
            $this->pdo = (new PdoConnectionFactory())->connect($config['dsn'], $config['user'], $config['password']);
        }
        self::assertSame('invalid_token', $result);
    }

    /** @return iterable<string, array{string}> */
    public static function ownerLockedOperations(): iterable
    {
        foreach (['ingest', 'create_link', 'revoke_link', 'update_grant', 'revoke_grant', 'public_position', 'reciprocal_grant'] as $operation) {
            yield $operation => [$operation];
        }
    }

    #[DataProvider('ownerLockedOperations')]
    public function testDataOperationsDoNotDeadlockWithOwnerChanges(string $operation): void
    {
        if (!function_exists('pcntl_fork')) {
            self::markTestSkipped('pcntl is required for the concurrent transaction test.');
        }
        $config = require dirname(__DIR__, 2) . '/fixtures/config/database.php';
        if (!is_array($config) || !is_string($config['dsn'] ?? null) || !is_string($config['user'] ?? null) || !is_string($config['password'] ?? null)) {
            throw new \RuntimeException('Invalid database fixture.');
        }
        $clock = new SystemClock();
        $now = $clock->now();
        $accounts = new PdoAccountStore($this->pdo, $this->tables);
        $passwords = new PasswordService(str_repeat('p', 32), false);
        $hash = $passwords->hash('parallel password 12');
        $owner = $accounts->activateUser($accounts->createPendingUser('cross-flow-owner@example.test', $hash, 'de', $now)->id, $now)->id;
        $recipient = $accounts->activateUser($accounts->createPendingUser('cross-flow-recipient@example.test', $hash, 'de', $now)->id, $now)->id;
        $devices = new PdoDeviceRepository($this->pdo, $this->tables);
        $device = $devices->insert($owner, null, 'Cross-flow device', null, $now);
        $tokens = new TokenService();
        $token = $tokens->generate('dvt_');
        $devices->insertToken($device->id, 1, $tokens->prefix($token), $tokens->hash($token), $now);
        $body = json_encode([['timestamp' => $now->format('Y-m-d\TH:i:s.v\Z'), 'latitude' => 47, 'longitude' => 12]], JSON_THROW_ON_ERROR);
        (new IngestService(new PdoPositionRepository($this->pdo, $this->tables)))->ingest($token, self::positionBatch($body));
        $sharing = new SharingService(new PdoSharingRepository($this->pdo, $this->tables), new AccessPolicy(new PdoAccessRepository($this->pdo, $this->tables)), $clock);
        $grant = $sharing->grant($owner, $owner, $recipient, 'device', $device->id, 'read');
        $link = $sharing->createAnonymousLink($owner, $device->id, 'Public');
        $resultFile = tempnam(sys_get_temp_dir(), 'tracking-cross-flow-');
        self::assertIsString($resultFile);
        $this->pdo->beginTransaction();
        $accounts->lockUserForUpdate($owner);
        $pid = pcntl_fork();
        if ($pid === -1) {
            $this->pdo->rollBack();
            unlink($resultFile);
            throw new \RuntimeException('Could not fork cross-flow worker.');
        }
        if ($pid === 0) {
            try {
                $pdo = (new PdoConnectionFactory())->connect($config['dsn'], $config['user'], $config['password']);
                $service = new SharingService(new PdoSharingRepository($pdo, $this->tables), new AccessPolicy(new PdoAccessRepository($pdo, $this->tables)), $clock);
                match ($operation) {
                    'ingest' => (new IngestService(new PdoPositionRepository($pdo, $this->tables)))->ingest($token, self::positionBatch($body)),
                    'create_link' => $service->createAnonymousLink($owner, $device->id, 'New public link'),
                    'revoke_link' => $service->revokeAnonymousLinkByPublicId($owner, $link['link']->publicId),
                    'update_grant' => $service->updateGrant($owner, $grant->id, 'manage'),
                    'revoke_grant' => $service->revokeGrant($owner, $grant->id),
                    'public_position' => $service->anonymousPosition($link['token']),
                    'reciprocal_grant' => $service->grant($recipient, $recipient, $owner, 'account', null, 'read'),
                };
                file_put_contents($resultFile, 'success');
            } catch (IngestException|SharingException) {
                file_put_contents($resultFile, 'rejected');
            } catch (\Throwable $error) {
                file_put_contents($resultFile, $error::class . ':' . $error->getMessage());
            }
            $deadline = microtime(true) + 30;
            while (!is_file($resultFile . '.release') && microtime(true) < $deadline) {
                usleep(1000);
            }
            exit(0);
        }
        try {
            $waiting = false;
            $deadline = microtime(true) + 15;
            do {
                $query = $this->pdo->query('SELECT INFO FROM information_schema.PROCESSLIST WHERE ID <> CONNECTION_ID()');
                if ($query === false) {
                    throw new \RuntimeException('Could not inspect cross-flow wait.');
                }
                foreach ($query->fetchAll(PDO::FETCH_COLUMN) as $sql) {
                    if (is_string($sql) && str_contains($sql, $this->tables->resolve('users')) && str_contains($sql, 'FOR UPDATE')) {
                        $waiting = true;
                        break;
                    }
                }
                if (!$waiting) {
                    usleep(10000);
                }
            } while (!$waiting && microtime(true) < $deadline);
            self::assertTrue($waiting, 'The concurrent operation must reach the held account lock.');
            if ($operation === 'reciprocal_grant') {
                $sharing->grant($owner, $owner, $recipient, 'account', null, 'manage');
            } else {
                $this->accountService($this->pdo, $this->tables)->deleteOwnAccount($owner, 'parallel password 12');
            }
            $this->pdo->commit();
        } finally {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            touch($resultFile . '.release');
            $status = 0;
            pcntl_waitpid($pid, $status);
            $result = file_get_contents($resultFile);
            unlink($resultFile);
            unlink($resultFile . '.release');
            $this->pdo = (new PdoConnectionFactory())->connect($config['dsn'], $config['user'], $config['password']);
        }
        self::assertSame($operation === 'reciprocal_grant' ? 'success' : 'rejected', $result);
        $remainingOwner = (new PdoAccountStore($this->pdo, $this->tables))->findUserById($owner);
        if ($operation === 'reciprocal_grant') {
            self::assertNotNull($remainingOwner);
        } else {
            self::assertNull($remainingOwner);
        }
    }

    public function testGrantToOperatorDoesNotDeadlockWhenOperatorDeletesGrantOwner(): void
    {
        if (!function_exists('pcntl_fork')) {
            self::markTestSkipped('pcntl is required for the concurrent transaction test.');
        }
        $config = require dirname(__DIR__, 2) . '/fixtures/config/database.php';
        if (!is_array($config) || !is_string($config['dsn'] ?? null) || !is_string($config['user'] ?? null) || !is_string($config['password'] ?? null)) {
            throw new \RuntimeException('Invalid database fixture.');
        }
        $clock = new SystemClock();
        $now = $clock->now();
        $accounts = new PdoAccountStore($this->pdo, $this->tables);
        $passwords = new PasswordService(str_repeat('p', 32), false);
        $owner = $accounts->activateUser($accounts->createPendingUser('operator-grant-owner@example.test', 'unused hash', 'de', $now)->id, $now)->id;
        $operator = $this->createOperator($accounts, $passwords, 'operator-grant-recipient@example.test', $now);
        // A realistic user/role cardinality exercises the role-first join plan.
        for ($index = 0; $index < 50; ++$index) {
            $extra = $accounts->createPendingUser('operator-lock-padding-' . $index . '@example.test', 'unused hash', 'de', $now);
            $accounts->activateUser($extra->id, $now);
        }
        $statistics = $this->pdo->query('ANALYZE TABLE ' . $this->tables->resolve('users') . ', ' . $this->tables->resolve('user_roles'));
        self::assertNotFalse($statistics);
        $statistics->fetchAll();
        $resultFile = tempnam(sys_get_temp_dir(), 'tracking-operator-grant-');
        self::assertIsString($resultFile);
        $this->pdo->beginTransaction();
        $accounts->lockOperatorRoles();
        $pid = pcntl_fork();
        if ($pid === -1) {
            $this->pdo->rollBack();
            unlink($resultFile);
            throw new \RuntimeException('Could not fork operator grant worker.');
        }
        if ($pid === 0) {
            try {
                $pdo = (new PdoConnectionFactory())->connect($config['dsn'], $config['user'], $config['password']);
                $sharing = new SharingService(new PdoSharingRepository($pdo, $this->tables), new AccessPolicy(new PdoAccessRepository($pdo, $this->tables)), $clock);
                $sharing->grant($owner, $owner, $operator, 'account', null, 'read');
                file_put_contents($resultFile, 'success');
            } catch (\Throwable $error) {
                file_put_contents($resultFile, $error::class . ':' . $error->getMessage());
            }
            $deadline = microtime(true) + 30;
            while (!is_file($resultFile . '.release') && microtime(true) < $deadline) {
                usleep(1000);
            }
            exit(0);
        }
        try {
            $ready = false;
            $lastWaitingQuery = '';
            $deadline = microtime(true) + 15;
            do {
                if (file_get_contents($resultFile) !== '') {
                    $ready = true;
                    break;
                }
                $query = $this->pdo->query('SELECT INFO FROM information_schema.PROCESSLIST WHERE ID <> CONNECTION_ID()');
                if ($query === false) {
                    throw new \RuntimeException('Could not inspect operator grant wait.');
                }
                foreach ($query->fetchAll(PDO::FETCH_COLUMN) as $sql) {
                    if (is_string($sql) && str_contains($sql, $this->tables->resolve('users'))) {
                        $lastWaitingQuery = $sql;
                    }
                    if (is_string($sql) && str_contains($sql, $this->tables->resolve('users')) && str_contains($sql, 'FOR UPDATE')) {
                        $ready = true;
                        break;
                    }
                }
                if (!$ready) {
                    usleep(10000);
                }
            } while (!$ready && microtime(true) < $deadline);
            self::assertTrue($ready, 'The grant must complete or reach the operator user lock: ' . $lastWaitingQuery);
            $this->accountService($this->pdo, $this->tables)->deleteUser($operator, $owner);
            $this->pdo->commit();
        } finally {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            touch($resultFile . '.release');
            $status = 0;
            pcntl_waitpid($pid, $status);
            $result = file_get_contents($resultFile);
            unlink($resultFile);
            unlink($resultFile . '.release');
            $this->pdo = (new PdoConnectionFactory())->connect($config['dsn'], $config['user'], $config['password']);
        }
        self::assertSame('success', $result);
        $after = new PdoAccountStore($this->pdo, $this->tables);
        self::assertNull($after->findUserById($owner));
        self::assertSame(1, $after->countActiveOperators());
    }

    public function testConcurrentVerificationResendsCreateOneTokenAndEnforceCooldownAtomically(): void
    {
        if (!function_exists('pcntl_fork')) {
            self::markTestSkipped('pcntl is required for the concurrent transaction test.');
        }
        $config = require dirname(__DIR__, 2) . '/fixtures/config/database.php';
        if (!is_array($config) || !is_string($config['dsn'] ?? null) || !is_string($config['user'] ?? null) || !is_string($config['password'] ?? null)) {
            throw new \RuntimeException('Invalid database fixture.');
        }
        $email = 'parallel-resend@example.test';
        $accounts = new PdoAccountStore($this->pdo, $this->tables);
        $now = (new SystemClock())->now();
        $user = $accounts->createPendingUser($email, (new PasswordService(str_repeat('p', 32), false))->hash('parallel password 12'), 'de', $now);
        $resultFiles = [tempnam(sys_get_temp_dir(), 'tracking-resend-'), tempnam(sys_get_temp_dir(), 'tracking-resend-')];
        if (!is_string($resultFiles[0]) || !is_string($resultFiles[1])) {
            throw new \RuntimeException('Could not create resend result files.');
        }
        $mailFile = tempnam(sys_get_temp_dir(), 'tracking-resend-mail-');
        if (!is_string($mailFile)) {
            throw new \RuntimeException('Could not create resend mail counter file.');
        }
        $children = [];
        foreach ($resultFiles as $resultFile) {
            $pid = pcntl_fork();
            if ($pid === -1) {
                throw new \RuntimeException('Could not fork resend worker.');
            }
            if ($pid === 0) {
                try {
                    $pdo = (new PdoConnectionFactory())->connect($config['dsn'], $config['user'], $config['password']);
                    $service = $this->accountService($pdo, $this->tables, new CountingConcurrencyMailer($mailFile));
                    $service->resendVerification($email, 'de', 'parallel-test');
                    file_put_contents($resultFile, 'success');
                    exit(0);
                } catch (\Throwable $error) {
                    $reason = $error instanceof \TrackingPlatform\Auth\AuthException ? $error->reason : 'unexpected';
                    file_put_contents($resultFile, 'error:' . $reason);
                    exit(0);
                }
            }
            $children[] = $pid;
        }
        foreach ($children as $child) {
            $status = 0;
            pcntl_waitpid($child, $status);
            if (!is_int($status)) {
                throw new \RuntimeException('Invalid child status.');
            }
            self::assertTrue(pcntl_wifexited($status));
        }

        $this->pdo = (new PdoConnectionFactory())->connect($config['dsn'], $config['user'], $config['password']);
        $tokenCount = $this->pdo->prepare('SELECT COUNT(*) FROM ' . $this->tables->resolve('user_email_verification_tokens') . ' WHERE user_id = ? AND used_at IS NULL AND invalidated_at IS NULL');
        $tokenCount->execute([$user->id]);
        self::assertSame(1, (int) $tokenCount->fetchColumn());
        $results = array_map(static fn(string $file): string => (string) file_get_contents($file), $resultFiles);
        self::assertCount(2, array_filter($results, static fn(string $result): bool => $result === 'success'));
        self::assertSame(1, (int) trim((string) file_get_contents($mailFile)));
        foreach ($resultFiles as $file) {
            unlink($file);
        }
        unlink($mailFile);
    }

    private function accountService(PDO $pdo, TableNameResolver $tables, ?Mailer $mailer = null): AccountService
    {
        $clock = new SystemClock();
        $store = new PdoAccountStore($pdo, $tables);
        $sessions = new SessionService(new PdoSessionStore($pdo, $tables), $clock, new SessionConfig('parallel_session', true, true, 'Lax', 43200, 2592000), new TokenService(), str_repeat('k', 32), userStatus: $store);

        return new AccountService($store, new PasswordService(str_repeat('p', 32), false), $sessions, new AccessPolicy(new PdoAccessRepository($pdo, $tables)), $clock, new TokenService(), $mailer ?? new NullConcurrencyMailer(), new LegalConfig('terms-v1', 'privacy-v1'), 'https://example.test/tracking');
    }

    private function createOperator(PdoAccountStore $accounts, PasswordService $passwords, string $email, DateTimeImmutable $now): int
    {
        $user = $accounts->createPendingUser($email, $passwords->hash('parallel password 12'), 'de', $now);
        $active = $accounts->activateUser($user->id, $now);
        $statement = $this->pdo->prepare('INSERT INTO ' . $this->tables->resolve('user_roles') . ' (user_id, role_key, granted_by_user_id, granted_at, revoked_at) VALUES (?, ?, ?, ?, NULL)');
        $statement->execute([$active->id, 'operator', $active->id, $now->format('Y-m-d H:i:s.v')]);

        return $active->id;
    }
}

final class NullConcurrencyMailer implements Mailer
{
    public function send(string $recipient, string $subject, string $body, ?string $htmlBody = null): void {}
}

final class CountingConcurrencyMailer implements Mailer
{
    public function __construct(private readonly string $counterFile) {}

    public function send(string $recipient, string $subject, string $body, ?string $htmlBody = null): void
    {
        $handle = fopen($this->counterFile, 'c+b');
        if ($handle === false || !flock($handle, LOCK_EX)) {
            if (is_resource($handle)) {
                fclose($handle);
            }
            throw new \RuntimeException('Could not lock resend mail counter.');
        }
        try {
            rewind($handle);
            $value = stream_get_contents($handle);
            $count = $value === false || trim($value) === '' ? 0 : (int) trim($value);
            rewind($handle);
            if (!ftruncate($handle, 0) || fwrite($handle, (string) ($count + 1)) === false || !fflush($handle)) {
                throw new \RuntimeException('Could not update resend mail counter.');
            }
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }
}
