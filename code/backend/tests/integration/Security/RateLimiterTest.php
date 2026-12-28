<?php

declare(strict_types=1);

namespace TrackingPlatform\Tests\Integration\Security;

use DateTimeImmutable;
use TrackingPlatform\Shared\Database\MigrationRunnerFactory;
use TrackingPlatform\Shared\Security\RateLimiter;
use TrackingPlatform\Tests\Support\DatabaseTestCase;

final class RateLimiterTest extends DatabaseTestCase
{
    public function testUnchangedClockDoesNotRefillFractionsAndOlderRequestsDoNotRewindUpdatedAt(): void
    {
        MigrationRunnerFactory::create($this->pdo, $this->tables, dirname(__DIR__, 3) . '/source/database/migrations')->apply();
        $limiter = new RateLimiter($this->pdo, $this->tables);
        $now = new DateTimeImmutable('2026-10-15T00:00:00.000900Z');
        $scope = hash('sha256', 'fractional-clock', true);
        self::assertTrue($limiter->consume('fractional_clock', $scope, 1, 1000.0, $now)['allowed']);
        self::assertFalse($limiter->consume('fractional_clock', $scope, 1, 1000.0, $now)['allowed']);
        self::assertFalse($limiter->consume('fractional_clock', $scope, 1, 1000.0, $now)['allowed']);
        self::assertTrue($limiter->consume('fractional_clock', $scope, 1, 1000.0, $now->modify('+1 millisecond'))['allowed']);
        self::assertFalse($limiter->consume('fractional_clock', $scope, 1, 1000.0, $now)['allowed']);
        $query = $this->pdo->prepare('SELECT last_refilled_at, updated_at FROM ' . $this->tables->resolve('rate_limit_buckets') . ' WHERE bucket_class = ? AND scope_hash = ?');
        $query->execute(['fractional_clock', $scope]);
        self::assertSame(['last_refilled_at' => '2026-10-15 00:00:00.001', 'updated_at' => '2026-10-15 00:00:00.001'], $query->fetch(\PDO::FETCH_ASSOC));
    }

    public function testBurstAndRefillAreScopedAndCallerTransactionCanRollBack(): void
    {
        MigrationRunnerFactory::create($this->pdo, $this->tables, dirname(__DIR__, 3) . '/source/database/migrations')->apply();
        $limiter = new RateLimiter($this->pdo, $this->tables);
        $now = new DateTimeImmutable('2026-10-15T00:00:00.000Z');
        $first = hash('sha256', '192.0.2.1', true);
        $second = hash('sha256', '192.0.2.2', true);
        for ($i = 0; $i < 30; ++$i) {
            self::assertTrue($limiter->consume('auth_failures_ip', $first, 30, 0.5, $now)['allowed']);
        }
        self::assertSame(['allowed' => false, 'retry_after' => 2], $limiter->consume('auth_failures_ip', $first, 30, 0.5, $now));
        self::assertTrue($limiter->consume('auth_failures_ip', $second, 30, 0.5, $now)['allowed']);
        self::assertTrue($limiter->consume('auth_failures_ip', $first, 30, 0.5, $now->modify('+2 seconds'))['allowed']);
        $this->pdo->beginTransaction();
        self::assertTrue($limiter->consume('transaction_test', $first, 1, 0.5, $now)['allowed']);
        self::assertTrue($this->pdo->inTransaction());
        $this->pdo->rollBack();
        self::assertTrue($limiter->consume('transaction_test', $first, 1, 0.5, $now)['allowed']);
    }
}
