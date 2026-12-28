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

interface SessionStore
{
    public function createSession(int $userId, string $tokenHash, DateTimeImmutable $createdAt, DateTimeImmutable $idleExpiresAt, DateTimeImmutable $absoluteExpiresAt): SessionRecord;

    public function findByTokenHash(string $tokenHash): ?SessionRecord;

    public function touchSession(int $sessionId, DateTimeImmutable $lastUsedAt, DateTimeImmutable $idleExpiresAt): void;

    public function revokeSession(int $sessionId, string $reason, DateTimeImmutable $at): void;

    public function revokeOtherSessions(int $userId, int $exceptSessionId, string $reason, DateTimeImmutable $at): void;

    public function revokeAllSessions(int $userId, string $reason, DateTimeImmutable $at): void;
}
