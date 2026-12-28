<?php

declare(strict_types=1);

namespace TrackingPlatform\Auth;

if (PHP_SAPI !== 'cli') {
    $scriptFilename = $_SERVER['SCRIPT_FILENAME'] ?? null;
    if (is_string($scriptFilename) && realpath($scriptFilename) === realpath(__FILE__)) {
        http_response_code(404);
        exit;
    }
}

use DateTimeImmutable;
use TrackingPlatform\Users\UserRecord;

interface AccountStore extends SessionUserStatus
{
    public function transaction(callable $operation): mixed;

    public function findUserByEmail(string $email): ?UserRecord;

    public function findUserById(int $userId): ?UserRecord;

    public function lockUserForUpdate(int $userId): ?UserRecord;

    public function deleteExpiredPendingUsers(DateTimeImmutable $before, int $limit): int;

    public function deleteExpiredPendingUserByEmail(string $email, DateTimeImmutable $before): bool;

    public function lockOperatorRoles(): void;

    public function isActiveOperator(int $userId): bool;

    public function setPreferredLocale(int $userId, string $locale, DateTimeImmutable $changedAt): UserRecord;

    public function checkAndRecordLogin(string $email, string $remoteAddress, DateTimeImmutable $now): bool;

    public function createPendingUser(string $email, string $passwordHash, string $locale, DateTimeImmutable $now): UserRecord;

    public function addLegalConsent(int $userId, string $kind, string $version, string $source, DateTimeImmutable $acceptedAt): void;

    public function hasCurrentLegalConsents(int $userId, string $termsVersion, string $privacyVersion): bool;

    public function saveActionToken(string $kind, int $userId, string $tokenHash, ?string $newEmail, DateTimeImmutable $createdAt, DateTimeImmutable $expiresAt): void;

    public function invalidateOpenActionTokens(string $kind, int $userId, DateTimeImmutable $at): void;

    public function latestOpenActionTokenCreatedAt(string $kind, int $userId): ?DateTimeImmutable;

    public function findActionTokenUserId(string $kind, string $tokenHash): ?int;

    public function consumeActionToken(string $kind, string $tokenHash, DateTimeImmutable $now): ?ActionToken;

    public function activateUser(int $userId, DateTimeImmutable $verifiedAt): UserRecord;

    public function replaceEmail(int $userId, string $email, DateTimeImmutable $changedAt): UserRecord;

    public function updatePassword(int $userId, string $passwordHash, DateTimeImmutable $changedAt): UserRecord;

    public function resetLoginFailures(int $userId): void;

    public function recordLoginFailure(int $userId, DateTimeImmutable $windowStartedAt, int $failedCount, ?DateTimeImmutable $lockedUntil): void;

    public function suspendUser(int $userId, int $actorUserId, string $reason, DateTimeImmutable $at): UserRecord;

    public function unsuspendUser(int $userId, DateTimeImmutable $at): UserRecord;

    public function deleteUserAggregate(int $userId): void;

    public function countActiveOperators(): int;

    public function consumeRegistrationRateLimit(string $remoteAddress, DateTimeImmutable $now): ?int;

    public function consumePasswordResetRateLimit(string $email, string $remoteAddress, DateTimeImmutable $now): ?int;

    public function isDisposableEmailDomain(string $domain): bool;
}
