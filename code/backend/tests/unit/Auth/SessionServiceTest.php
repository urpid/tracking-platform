<?php

declare(strict_types=1);

namespace TrackingPlatform\BackendTests\Unit\Auth;

use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;
use TrackingPlatform\Auth\SessionRecord;
use TrackingPlatform\Auth\SessionService;
use TrackingPlatform\Auth\SessionStore;
use TrackingPlatform\Auth\SessionUserStatus;
use TrackingPlatform\Shared\Config\SessionConfig;
use TrackingPlatform\Shared\Security\TokenService;
use TrackingPlatform\Tests\Support\FrozenClock;

final class SessionServiceTest extends TestCase
{
    public function testItStoresOnlyTheHashAndReturnsTheRawTokenOnce(): void
    {
        $store = new InMemorySessionStore();
        $service = $this->service($store);

        $credentials = $service->create(7);

        self::assertNotSame('', $credentials->token);
        self::assertNotSame($credentials->token, $store->records[0]->tokenHash);
        self::assertSame(hash('sha256', $credentials->token, true), $store->records[0]->tokenHash);
        self::assertSame(7, $credentials->session->userId);
    }

    public function testIdleTouchIsThrottledAndCannotPassAbsoluteExpiry(): void
    {
        $store = new InMemorySessionStore();
        $clock = new FrozenClock($this->time('2026-10-15 12:00:00.000'));
        $service = new SessionService($store, $clock, $this->configuration(), new TokenService(), str_repeat('k', 32));
        $credentials = $service->create(7);

        $clock->advance('PT4M');
        $first = $service->authenticate($credentials->token);
        self::assertNotNull($first);
        self::assertSame(0, $store->touches);

        $clock->advance('PT2M');
        $second = $service->authenticate($credentials->token);
        self::assertNotNull($second);
        self::assertSame(1, $store->touches);
        self::assertEquals($this->time('2026-10-16 00:06:00.000'), $second->idleExpiresAt);
        self::assertEquals($this->time('2026-11-14 12:00:00.000'), $second->absoluteExpiresAt);

        $clock->advance('P30D');
        self::assertNull($service->authenticate($credentials->token));
        self::assertSame('expired', $store->records[0]->revocationReason);
    }

    public function testIdleExpiryRejectsAtTheExactBoundary(): void
    {
        $store = new InMemorySessionStore();
        $clock = new FrozenClock($this->time('2026-10-15 12:00:00.000'));
        $service = new SessionService($store, $clock, $this->configuration(), new TokenService(), str_repeat('k', 32));
        $credentials = $service->create(7);

        $clock->advance('PT12H');

        self::assertNull($service->authenticate($credentials->token));
        self::assertSame('expired', $store->records[0]->revocationReason);
    }

    public function testSignedActivityCookiePreservesLogicalIdleTimeWhenDatabaseTouchIsThrottled(): void
    {
        $store = new InMemorySessionStore();
        $clock = new FrozenClock($this->time('2026-10-15 12:00:00.000'));
        $service = new SessionService($store, $clock, $this->configuration(), new TokenService(), str_repeat('k', 32), 86400);
        $credentials = $service->create(7);

        $clock->advance('PT4M59S');
        $activity = $service->activityCookie($credentials->token);
        $clock->advance('PT11H56M41S');

        $session = $service->authenticate($credentials->token, $activity);

        self::assertNotNull($session);
        self::assertEquals($this->time('2026-10-15 12:04:59.000'), $session->lastUsedAt);
        self::assertEquals($this->time('2026-10-16 00:04:59.000'), $session->idleExpiresAt);
        self::assertSame(0, $store->touches);
    }

    public function testActivityCookieSignedWithTheClientSessionSecretCannotExtendIdleTime(): void
    {
        $store = new InMemorySessionStore();
        $clock = new FrozenClock($this->time('2026-10-15 12:00:00.000'));
        $service = new SessionService($store, $clock, $this->configuration(), new TokenService(), str_repeat('k', 32), 86400);
        $credentials = $service->create(7);
        $timestamp = $clock->now()->getTimestamp() + 43199;
        $attackerSignature = rtrim(strtr(base64_encode(hash_hmac('sha256', 'TrackingPlatform:session-activity:v1:' . $timestamp, $credentials->token, true)), '+/', '-_'), '=');

        $clock->advance('PT12H');

        self::assertNull($service->authenticate($credentials->token, $timestamp . '.' . $attackerSignature));
        self::assertSame('expired', $store->records[0]->revocationReason);
    }

    public function testTouchThrottleUsesMillisecondsAtTheExactBoundary(): void
    {
        $store = new InMemorySessionStore();
        $clock = new FrozenClock($this->time('2026-10-15 12:00:00.250'));
        $service = new SessionService($store, $clock, $this->configuration(), new TokenService(), str_repeat('k', 32));
        $credentials = $service->create(7);

        $clock->advance('PT299S');
        self::assertNotNull($service->authenticate($credentials->token));
        self::assertSame(0, $store->touches);
        $clock->advance('PT1S');
        self::assertNotNull($service->authenticate($credentials->token));
        self::assertSame(1, $store->touches);
    }

    public function testSessionIsRevokedWhenTheUserBecomesSuspended(): void
    {
        $store = new InMemorySessionStore();
        $status = new TestSessionUserStatus(true);
        $service = new SessionService($store, new FrozenClock($this->time('2026-10-15 12:00:00.000')), $this->configuration(), new TokenService(), str_repeat('k', 32), 300, $status);
        $credentials = $service->create(7);
        $status->usable = false;

        self::assertNull($service->authenticate($credentials->token));
        self::assertSame('account_unusable', $store->records[0]->revocationReason);
    }

    public function testPendingVerificationSessionIsPreservedAndWorksOnceActivated(): void
    {
        $store = new InMemorySessionStore();
        $status = new TestSessionUserStatus(false, true);
        $service = new SessionService($store, new FrozenClock($this->time('2026-10-15 12:00:00.000')), $this->configuration(), new TokenService(), str_repeat('k', 32), 300, $status);
        $credentials = $service->create(7);

        self::assertNull($service->authenticate($credentials->token));
        self::assertNull($store->records[0]->revocationReason);
        self::assertTrue($service->isPendingVerificationSession($credentials->token));

        $status->usable = true;
        $status->pendingVerification = false;
        self::assertFalse($service->isPendingVerificationSession($credentials->token));
        self::assertNotNull($service->authenticate($credentials->token));
    }

    public function testExpiredPendingVerificationSessionIsRevokedOnAuthenticate(): void
    {
        $store = new InMemorySessionStore();
        $clock = new FrozenClock($this->time('2026-10-15 12:00:00.000'));
        $status = new TestSessionUserStatus(false, true);
        $service = new SessionService($store, $clock, $this->configuration(), new TokenService(), str_repeat('k', 32), 300, $status);
        $credentials = $service->create(7);

        $clock->advance('PT12H');
        self::assertFalse($service->isPendingVerificationSession($credentials->token));
        self::assertNull($service->authenticate($credentials->token));
        self::assertSame('expired', $store->records[0]->revocationReason);
    }

    public function testCookiePolicyIsReturnedForTheHttpAdapter(): void
    {
        $service = $this->service(new InMemorySessionStore());

        self::assertSame([
            'name' => 'tracking_session',
            'value' => 'ses_test',
            'path' => '/',
            'secure' => true,
            'httponly' => true,
            'samesite' => 'Lax',
        ], $service->cookie('ses_test'));
    }

    public function testCookiePathIsNormalizedForAHostedSubdirectory(): void
    {
        $service = new SessionService(new InMemorySessionStore(), new FrozenClock($this->time('2026-10-15 12:00:00.000')), $this->configuration(), new TokenService(), str_repeat('k', 32), 300, null, '/tracking');

        self::assertSame('/tracking/', $service->cookie('ses_test')['path']);
    }

    private function service(InMemorySessionStore $store): SessionService
    {
        return new SessionService($store, new FrozenClock($this->time('2026-10-15 12:00:00.000')), $this->configuration(), new TokenService(), str_repeat('k', 32));
    }

    private function configuration(): SessionConfig
    {
        return new SessionConfig('tracking_session', true, true, 'Lax', 43200, 2592000);
    }

    private function time(string $value): DateTimeImmutable
    {
        return new DateTimeImmutable($value, new DateTimeZone('UTC'));
    }
}

final class InMemorySessionStore implements SessionStore
{
    /** @var list<SessionRecord> */
    public array $records = [];
    public int $touches = 0;
    private int $nextId = 1;

    public function createSession(int $userId, string $tokenHash, DateTimeImmutable $createdAt, DateTimeImmutable $idleExpiresAt, DateTimeImmutable $absoluteExpiresAt): SessionRecord
    {
        $record = new SessionRecord($this->nextId++, $userId, $tokenHash, $createdAt, $createdAt, $idleExpiresAt, $absoluteExpiresAt, null, null);
        $this->records[] = $record;
        return $record;
    }

    public function findByTokenHash(string $tokenHash): ?SessionRecord
    {
        foreach ($this->records as $record) {
            if (hash_equals($record->tokenHash, $tokenHash)) {
                return $record;
            }
        }
        return null;
    }

    public function touchSession(int $sessionId, DateTimeImmutable $lastUsedAt, DateTimeImmutable $idleExpiresAt): void
    {
        $this->touches++;
        foreach ($this->records as $index => $record) {
            if ($record->id === $sessionId) {
                $this->records[$index] = new SessionRecord($record->id, $record->userId, $record->tokenHash, $record->createdAt, $lastUsedAt, $idleExpiresAt, $record->absoluteExpiresAt, $record->revokedAt, $record->revocationReason);
            }
        }
    }

    public function revokeSession(int $sessionId, string $reason, DateTimeImmutable $at): void
    {
        foreach ($this->records as $index => $record) {
            if ($record->id === $sessionId) {
                $this->records[$index] = new SessionRecord($record->id, $record->userId, $record->tokenHash, $record->createdAt, $record->lastUsedAt, $record->idleExpiresAt, $record->absoluteExpiresAt, $at, $reason);
            }
        }
    }

    public function revokeOtherSessions(int $userId, int $exceptSessionId, string $reason, DateTimeImmutable $at): void
    {
        foreach ($this->records as $index => $record) {
            if ($record->userId === $userId && $record->id !== $exceptSessionId && !$record->isRevoked()) {
                $this->records[$index] = new SessionRecord($record->id, $record->userId, $record->tokenHash, $record->createdAt, $record->lastUsedAt, $record->idleExpiresAt, $record->absoluteExpiresAt, $at, $reason);
            }
        }
    }

    public function revokeAllSessions(int $userId, string $reason, DateTimeImmutable $at): void
    {
        foreach ($this->records as $index => $record) {
            if ($record->userId === $userId && !$record->isRevoked()) {
                $this->records[$index] = new SessionRecord($record->id, $record->userId, $record->tokenHash, $record->createdAt, $record->lastUsedAt, $record->idleExpiresAt, $record->absoluteExpiresAt, $at, $reason);
            }
        }
    }
}

final class TestSessionUserStatus implements SessionUserStatus
{
    public function __construct(public bool $usable, public bool $pendingVerification = false) {}

    public function isSessionUserUsable(int $userId): bool
    {
        return $this->usable;
    }

    public function isSessionUserPendingVerification(int $userId): bool
    {
        return $this->pendingVerification;
    }
}
