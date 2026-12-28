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

final readonly class SessionRecord
{
    public function __construct(
        public int $id,
        public int $userId,
        public string $tokenHash,
        public \DateTimeImmutable $createdAt,
        public \DateTimeImmutable $lastUsedAt,
        public \DateTimeImmutable $idleExpiresAt,
        public \DateTimeImmutable $absoluteExpiresAt,
        public ?\DateTimeImmutable $revokedAt,
        public ?string $revocationReason,
    ) {}

    public function isRevoked(): bool
    {
        return $this->revokedAt !== null;
    }
}
