<?php

declare(strict_types=1);

namespace TrackingPlatform\Tests\Integration\Security;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use PDOException;
use TrackingPlatform\Auth\PdoAccountStore;
use TrackingPlatform\Shared\Database\MigrationRunnerFactory;
use TrackingPlatform\Shared\Security\RateLimiter;
use TrackingPlatform\Tests\Support\DatabaseTestCase;

final class SlidingWindowRateLimiterTest extends DatabaseTestCase
{
    private DateTimeZone $utc;

    protected function setUp(): void
    {
        parent::setUp();
        $this->utc = new DateTimeZone('UTC');
        MigrationRunnerFactory::create($this->pdo, $this->tables, dirname(__DIR__, 3) . '/source/database/migrations')->apply();
    }

    public function testWindowUsesExactExclusiveLowerBoundaryAndDoesNotRefillLikeABucket(): void
    {
        $limiter = new RateLimiter($this->pdo, $this->tables);
        $scope = hash('sha256', 'spread-over-window', true);
        $start = $this->time('2026-10-15 00:00:00.000');

        self::assertTrue($limiter->consumeSlidingWindow('test_sliding', $scope, 3, 3600, $start)['allowed']);
        self::assertTrue($limiter->consumeSlidingWindow('test_sliding', $scope, 3, 3600, $start->modify('+1800 seconds'))['allowed']);
        self::assertTrue($limiter->consumeSlidingWindow('test_sliding', $scope, 3, 3600, $start->modify('+3599 seconds'))['allowed']);
        self::assertSame(
            ['allowed' => false, 'retry_after' => 1],
            $limiter->consumeSlidingWindow('test_sliding', $scope, 3, 3600, $start->modify('+3599 seconds')),
        );
        self::assertTrue($limiter->consumeSlidingWindow('test_sliding', $scope, 3, 3600, $start->modify('+3600 seconds'))['allowed']);
    }

    public function testRegistrationIpAndGlobalScopesAreIndependentAndRejectedRequestAddsNoEvent(): void
    {
        $limiter = new RateLimiter($this->pdo, $this->tables);
        $ipScope = hash('sha256', '192.0.2.10', true);
        $globalScope = hash('sha256', 'global', true);
        $now = $this->time('2026-10-15 00:00:00.000');
        for ($index = 0; $index < 5; ++$index) {
            self::assertTrue($limiter->consumeSlidingWindow('registrations_ip', $ipScope, 5, 3600, $now)['allowed']);
        }
        self::assertFalse($limiter->consumeSlidingWindow('registrations_ip', $ipScope, 5, 3600, $now)['allowed']);
        self::assertTrue($limiter->consumeSlidingWindow('registrations_global', $globalScope, 100, 3600, $now)['allowed']);
        self::assertSame(5, $this->eventCount('registrations_ip', $ipScope));
        self::assertSame(1, $this->eventCount('registrations_global', $globalScope));
    }

    public function testPasswordResetEmailAndIpScopeIsIndependent(): void
    {
        $store = new PdoAccountStore($this->pdo, $this->tables);
        $now = $this->time('2026-10-15 00:00:00.000');
        for ($index = 0; $index < 3; ++$index) {
            self::assertNull($store->consumePasswordResetRateLimit('one@example.test', '192.0.2.20', $now));
        }
        self::assertSame(3600, $store->consumePasswordResetRateLimit('one@example.test', '192.0.2.20', $now));
        self::assertSame(1, $store->consumePasswordResetRateLimit('one@example.test', '192.0.2.20', $now->modify('+3599 seconds')));
        self::assertNull($store->consumePasswordResetRateLimit('one@example.test', '192.0.2.20', $now->modify('+3600 seconds')));
        self::assertNull($store->consumePasswordResetRateLimit('two@example.test', '192.0.2.20', $now));
        self::assertNull($store->consumePasswordResetRateLimit('one@example.test', '192.0.2.21', $now));
    }

    public function testInvalidDeviceAuthenticationUsesThirtyAttemptMinuteWindow(): void
    {
        $limiter = new RateLimiter($this->pdo, $this->tables);
        $scope = hash('sha256', '203.0.113.12', true);
        $now = $this->time('2026-10-15 00:00:00.000');
        for ($index = 0; $index < 30; ++$index) {
            self::assertTrue($limiter->consumeSlidingWindow('auth_failures_ip', $scope, 30, 60, $now)['allowed']);
        }
        self::assertSame(
            ['allowed' => false, 'retry_after' => 60],
            $limiter->consumeSlidingWindow('auth_failures_ip', $scope, 30, 60, $now),
        );
        self::assertSame(30, $this->eventCount('auth_failures_ip', $scope));
        self::assertTrue($limiter->consumeSlidingWindow('auth_failures_ip', $scope, 30, 60, $this->time('2026-10-15 00:01:00.000'))['allowed']);
    }

    public function testRegistrationScopesAreAtomicWhenGlobalWindowRejects(): void
    {
        $limiter = new RateLimiter($this->pdo, $this->tables);
        $globalScope = hash('sha256', 'global', true);
        $now = $this->time('2026-10-15 00:00:00.000');
        for ($index = 0; $index < 100; ++$index) {
            self::assertTrue($limiter->consumeSlidingWindow('registrations_global', $globalScope, 100, 3600, $now)['allowed']);
        }

        $store = new PdoAccountStore($this->pdo, $this->tables);
        self::assertSame(3600, $store->consumeRegistrationRateLimit('192.0.2.30', $now));
        self::assertSame(0, $this->eventCount('registrations_ip', hash('sha256', '192.0.2.30', true)));
        self::assertSame(100, $this->eventCount('registrations_global', $globalScope));
    }

    public function testRetryAfterRoundsUpAndOuterTransactionCanRollBackEvent(): void
    {
        $limiter = new RateLimiter($this->pdo, $this->tables);
        $scope = hash('sha256', 'retry-after', true);
        $start = $this->time('2026-10-15 00:00:00.000');
        self::assertTrue($limiter->consumeSlidingWindow('test_retry', $scope, 1, 60, $start)['allowed']);
        self::assertSame(
            ['allowed' => false, 'retry_after' => 2],
            $limiter->consumeSlidingWindow('test_retry', $scope, 1, 60, $this->time('2026-10-15 00:00:58.001')),
        );

        $this->pdo->beginTransaction();
        self::assertTrue($limiter->consumeSlidingWindow('transaction_window', $scope, 1, 60, $start)['allowed']);
        $this->pdo->rollBack();
        self::assertTrue($limiter->consumeSlidingWindow('transaction_window', $scope, 1, 60, $start)['allowed']);
    }

    public function testOuterRepeatableReadTransactionFailsAtomicallyOnMariaDbSnapshotCheck(): void
    {
        $limiter = new RateLimiter($this->pdo, $this->tables);
        $scope = hash('sha256', 'snapshot-regression', true);
        $bucketClass = 'snapshot_window';
        $start = $this->time('2026-10-15 00:00:00.000');
        $setting = $this->pdo->query("SHOW VARIABLES LIKE 'innodb_snapshot_isolation'")->fetch(PDO::FETCH_ASSOC);
        if (!is_array($setting) || strtoupper((string) ($setting['Value'] ?? '')) !== 'ON') {
            self::markTestSkipped('MariaDB snapshot isolation is not enabled.');
        }
        $buckets = $this->tables->resolve('rate_limit_buckets');
        $insertBucket = $this->pdo->prepare(
            'INSERT INTO ' . $buckets . ' (bucket_class, scope_hash, token_balance, capacity, refill_per_second, last_refilled_at, updated_at) VALUES (?, ?, 0, 1, 1, ?, ?)',
        );
        $stamp = $start->format('Y-m-d H:i:s.v');
        $insertBucket->execute([$bucketClass, $scope, $stamp, $stamp]);

        $this->pdo->beginTransaction();
        $snapshot = $this->pdo->query('SELECT COUNT(*) FROM ' . $this->tables->resolve('rate_limit_events') . ' WHERE bucket_class = ' . $this->pdo->quote($bucketClass));
        self::assertSame(0, (int) $snapshot->fetchColumn());

        $fixture = require dirname(__DIR__, 2) . '/fixtures/config/database.php';
        if (!is_array($fixture) || !is_string($fixture['dsn'] ?? null) || !is_string($fixture['user'] ?? null) || !is_string($fixture['password'] ?? null)) {
            self::fail('The database fixture is invalid.');
        }
        $secondPdo = new PDO($fixture['dsn'], $fixture['user'], $fixture['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        self::assertTrue((new RateLimiter($secondPdo, $this->tables))->consumeSlidingWindow($bucketClass, $scope, 1, 60, $start)['allowed']);

        try {
            $limiter->consumeSlidingWindow($bucketClass, $scope, 1, 60, $start);
            self::fail('The snapshot-isolated outer transaction must be rejected atomically.');
        } catch (PDOException $error) {
            self::assertStringContainsString('1020', $error->getMessage());
        }
        if ($this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
        self::assertSame(1, $this->eventCount($bucketClass, $scope));
        self::assertSame(
            ['allowed' => false, 'retry_after' => 60],
            (new RateLimiter($this->pdo, $this->tables))->consumeSlidingWindow($bucketClass, $scope, 1, 60, $start),
        );
    }

    public function testCurrentReadSeesCommittedEventWhenSnapshotIsolationIsDisabledForThisTest(): void
    {
        $setting = $this->pdo->query("SHOW VARIABLES LIKE 'innodb_snapshot_isolation'")->fetch(PDO::FETCH_ASSOC);
        if (!is_array($setting) || !array_key_exists('Value', $setting)) {
            self::markTestSkipped('MariaDB snapshot isolation is unavailable.');
        }
        $wasEnabled = strtoupper((string) $setting['Value']) === 'ON';
        $limiter = new RateLimiter($this->pdo, $this->tables);
        $scope = hash('sha256', 'snapshot-current-read', true);
        $bucketClass = 'snapshot_current_window';
        $start = $this->time('2026-10-15 00:00:00.000');
        $buckets = $this->tables->resolve('rate_limit_buckets');
        $insertBucket = $this->pdo->prepare(
            'INSERT INTO ' . $buckets . ' (bucket_class, scope_hash, token_balance, capacity, refill_per_second, last_refilled_at, updated_at) VALUES (?, ?, 0, 1, 1, ?, ?)',
        );
        $stamp = $start->format('Y-m-d H:i:s.v');
        $insertBucket->execute([$bucketClass, $scope, $stamp, $stamp]);

        $this->pdo->exec('SET SESSION innodb_snapshot_isolation = OFF');
        try {
            $this->pdo->beginTransaction();
            $snapshot = $this->pdo->query('SELECT COUNT(*) FROM ' . $this->tables->resolve('rate_limit_events') . ' WHERE bucket_class = ' . $this->pdo->quote($bucketClass));
            self::assertSame(0, (int) $snapshot->fetchColumn());
            $fixture = require dirname(__DIR__, 2) . '/fixtures/config/database.php';
            if (!is_array($fixture) || !is_string($fixture['dsn'] ?? null) || !is_string($fixture['user'] ?? null) || !is_string($fixture['password'] ?? null)) {
                self::fail('The database fixture is invalid.');
            }
            $secondPdo = new PDO($fixture['dsn'], $fixture['user'], $fixture['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            self::assertTrue((new RateLimiter($secondPdo, $this->tables))->consumeSlidingWindow($bucketClass, $scope, 1, 60, $start)['allowed']);
            self::assertSame(
                ['allowed' => false, 'retry_after' => 60],
                $limiter->consumeSlidingWindow($bucketClass, $scope, 1, 60, $start),
            );
        } finally {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            $this->pdo->exec('SET SESSION innodb_snapshot_isolation = ' . ($wasEnabled ? 'ON' : 'OFF'));
        }
        self::assertSame(1, $this->eventCount($bucketClass, $scope));
    }

    public function testConcurrentSameScopeAllowsOnlyOneRequest(): void
    {
        if (!function_exists('pcntl_fork') || !function_exists('stream_socket_pair')) {
            self::markTestSkipped('Process concurrency primitives are unavailable.');
        }
        $fixture = require dirname(__DIR__, 2) . '/fixtures/config/database.php';
        if (!is_array($fixture) || !is_string($fixture['dsn'] ?? null) || !is_string($fixture['user'] ?? null) || !is_string($fixture['password'] ?? null)) {
            self::fail('The database fixture is invalid.');
        }
        $scope = hash('sha256', 'concurrent-scope', true);
        $start = $this->time('2026-10-15 00:00:00.000');
        $results = [];
        $children = [];
        for ($index = 0; $index < 2; ++$index) {
            $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
            if ($pair === false) {
                self::markTestSkipped('A local socket pair could not be created.');
            }
            $resultPath = sys_get_temp_dir() . '/tracking-rate-result-' . bin2hex(random_bytes(8));
            $pid = pcntl_fork();
            if ($pid === -1) {
                self::fail('The rate-limit worker could not be forked.');
            }
            if ($pid === 0) {
                fclose($pair[0]);
                try {
                    fread($pair[1], 1);
                    $pdo = new PDO($fixture['dsn'], $fixture['user'], $fixture['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
                    $rate = (new RateLimiter($pdo, $this->tables))->consumeSlidingWindow('concurrent_window', $scope, 1, 60, $start);
                    file_put_contents($resultPath, json_encode($rate, JSON_THROW_ON_ERROR), LOCK_EX);
                    fclose($pair[1]);
                    exit(0);
                } catch (\Throwable $error) {
                    file_put_contents($resultPath, json_encode(['error' => $error->getMessage()], JSON_THROW_ON_ERROR), LOCK_EX);
                    fclose($pair[1]);
                    exit(1);
                }
            }
            fclose($pair[1]);
            $children[] = ['pid' => $pid, 'signal' => $pair[0], 'result' => $resultPath];
        }
        foreach ($children as $child) {
            fwrite($child['signal'], 'x');
            fclose($child['signal']);
        }
        foreach ($children as $child) {
            $status = 0;
            pcntl_waitpid($child['pid'], $status);
            if (!is_int($status)) {
                self::fail('The child process status was invalid.');
            }
            self::assertSame(0, pcntl_wexitstatus($status));
            $result = json_decode((string) file_get_contents($child['result']), true, 512, JSON_THROW_ON_ERROR);
            unlink($child['result']);
            $results[] = $result;
        }
        $this->pdo = new PDO($fixture['dsn'], $fixture['user'], $fixture['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        self::assertCount(2, $results);
        self::assertSame(1, count(array_filter($results, static function (mixed $result): bool {
            return is_array($result) && ($result['allowed'] ?? false) === true;
        })));
        self::assertSame(1, count(array_filter($results, static function (mixed $result): bool {
            return is_array($result) && ($result['allowed'] ?? true) === false;
        })));
        self::assertSame(1, $this->eventCount('concurrent_window', $scope));
    }

    public function testConcurrentDifferentScopeHashesDoNotDeadlockOnEmptyEventIndex(): void
    {
        if (!function_exists('pcntl_fork') || !function_exists('stream_socket_pair')) {
            self::markTestSkipped('Process concurrency primitives are unavailable.');
        }
        $fixture = require dirname(__DIR__, 2) . '/fixtures/config/database.php';
        if (!is_array($fixture) || !is_string($fixture['dsn'] ?? null) || !is_string($fixture['user'] ?? null) || !is_string($fixture['password'] ?? null)) {
            self::fail('The database fixture is invalid.');
        }
        $now = $this->time('2026-10-15 00:00:00.000');
        $children = [];
        foreach (['203.0.113.21', '203.0.113.22'] as $address) {
            $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
            if ($pair === false) {
                self::markTestSkipped('A local socket pair could not be created.');
            }
            $resultPath = sys_get_temp_dir() . '/tracking-different-scope-result-' . bin2hex(random_bytes(8));
            $pid = pcntl_fork();
            if ($pid === -1) {
                self::fail('The different-scope worker could not be forked.');
            }
            if ($pid === 0) {
                fclose($pair[0]);
                try {
                    fread($pair[1], 1);
                    $pdo = new PDO($fixture['dsn'], $fixture['user'], $fixture['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
                    $rate = (new RateLimiter($pdo, $this->tables))->consumeSlidingWindow('auth_failures_ip', hash('sha256', $address, true), 30, 60, $now);
                    file_put_contents($resultPath, json_encode($rate, JSON_THROW_ON_ERROR), LOCK_EX);
                    fclose($pair[1]);
                    exit(0);
                } catch (\Throwable $error) {
                    file_put_contents($resultPath, json_encode(['error' => $error->getMessage()], JSON_THROW_ON_ERROR), LOCK_EX);
                    fclose($pair[1]);
                    exit(1);
                }
            }
            fclose($pair[1]);
            $children[] = ['pid' => $pid, 'signal' => $pair[0], 'result' => $resultPath];
        }
        foreach ($children as $child) {
            fwrite($child['signal'], 'x');
            fclose($child['signal']);
        }
        $results = [];
        foreach ($children as $child) {
            pcntl_waitpid($child['pid'], $status);
            self::assertSame(0, pcntl_wexitstatus($status));
            $results[] = json_decode((string) file_get_contents($child['result']), true, 512, JSON_THROW_ON_ERROR);
            unlink($child['result']);
        }
        $this->pdo = new PDO($fixture['dsn'], $fixture['user'], $fixture['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        self::assertSame(2, count(array_filter($results, static fn(array $result): bool => ($result['allowed'] ?? false) === true)));
    }

    public function testConcurrentRegistrationScopesKeepGlobalLimitWithFreshTransactions(): void
    {
        if (!function_exists('pcntl_fork') || !function_exists('stream_socket_pair')) {
            self::markTestSkipped('Process concurrency primitives are unavailable.');
        }
        $fixture = require dirname(__DIR__, 2) . '/fixtures/config/database.php';
        if (!is_array($fixture) || !is_string($fixture['dsn'] ?? null) || !is_string($fixture['user'] ?? null) || !is_string($fixture['password'] ?? null)) {
            self::fail('The database fixture is invalid.');
        }
        $limiter = new RateLimiter($this->pdo, $this->tables);
        $globalScope = hash('sha256', 'global', true);
        $now = $this->time('2026-10-15 00:00:00.000');
        for ($index = 0; $index < 99; ++$index) {
            self::assertTrue($limiter->consumeSlidingWindow('registrations_global', $globalScope, 100, 3600, $now)['allowed']);
        }

        $children = [];
        foreach (['192.0.2.41', '192.0.2.42'] as $remoteAddress) {
            $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
            if ($pair === false) {
                self::markTestSkipped('A local socket pair could not be created.');
            }
            $resultPath = sys_get_temp_dir() . '/tracking-registration-result-' . bin2hex(random_bytes(8));
            $pid = pcntl_fork();
            if ($pid === -1) {
                self::fail('The registration rate-limit worker could not be forked.');
            }
            if ($pid === 0) {
                fclose($pair[0]);
                try {
                    fread($pair[1], 1);
                    $pdo = new PDO($fixture['dsn'], $fixture['user'], $fixture['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
                    $rate = (new PdoAccountStore($pdo, $this->tables))->consumeRegistrationRateLimit($remoteAddress, $now);
                    file_put_contents($resultPath, json_encode(['retry_after' => $rate], JSON_THROW_ON_ERROR), LOCK_EX);
                    fclose($pair[1]);
                    exit(0);
                } catch (\Throwable $error) {
                    file_put_contents($resultPath, json_encode(['error' => $error->getMessage()], JSON_THROW_ON_ERROR), LOCK_EX);
                    fclose($pair[1]);
                    exit(1);
                }
            }
            fclose($pair[1]);
            $children[] = ['pid' => $pid, 'signal' => $pair[0], 'result' => $resultPath, 'ip' => $remoteAddress];
        }
        foreach ($children as $child) {
            fwrite($child['signal'], 'x');
            fclose($child['signal']);
        }
        $results = [];
        foreach ($children as $child) {
            pcntl_waitpid($child['pid'], $status);
            self::assertSame(0, pcntl_wexitstatus($status));
            $results[] = ['ip' => $child['ip'], 'value' => json_decode((string) file_get_contents($child['result']), true, 512, JSON_THROW_ON_ERROR)];
            unlink($child['result']);
        }
        $this->pdo = new PDO($fixture['dsn'], $fixture['user'], $fixture['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        self::assertSame(1, count(array_filter($results, static fn(array $result): bool => ($result['value']['retry_after'] ?? null) === null)));
        self::assertSame(1, count(array_filter($results, static fn(array $result): bool => is_int($result['value']['retry_after'] ?? null))));
        self::assertSame(100, $this->eventCount('registrations_global', $globalScope));
        self::assertSame(1, $this->eventCount('registrations_ip', hash('sha256', $results[0]['ip'], true)) + $this->eventCount('registrations_ip', hash('sha256', $results[1]['ip'], true)));
    }

    private function time(string $value): DateTimeImmutable
    {
        return new DateTimeImmutable($value, $this->utc);
    }

    private function eventCount(string $bucketClass, string $scopeHash): int
    {
        $statement = $this->pdo->prepare('SELECT COUNT(*) FROM ' . $this->tables->resolve('rate_limit_events') . ' WHERE bucket_class = ? AND scope_hash = ?');
        $statement->execute([$bucketClass, $scopeHash]);

        return (int) $statement->fetchColumn();
    }
}
