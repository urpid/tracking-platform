<?php

declare(strict_types=1);

namespace TrackingPlatform\Users;

if (PHP_SAPI !== 'cli') {
    $scriptFilename = $_SERVER['SCRIPT_FILENAME'] ?? null;
    if (is_string($scriptFilename) && realpath($scriptFilename) === realpath(__FILE__)) {
        http_response_code(404);
        exit;
    }
}

final readonly class UserRecord
{
    public function __construct(
        public int $id,
        public string $publicId,
        public string $email,
        public string $passwordHash,
        public string $status,
        public ?\DateTimeImmutable $emailVerifiedAt,
        public int $loginFailedCount,
        public ?\DateTimeImmutable $loginFailedWindowAt,
        public ?\DateTimeImmutable $loginLockedUntil,
        public ?\DateTimeImmutable $passwordChangedAt,
        public string $preferredLocale,
        public ?\DateTimeImmutable $suspendedAt,
        public ?int $suspendedByUserId,
        public ?string $suspensionReason,
        public \DateTimeImmutable $createdAt,
        public \DateTimeImmutable $updatedAt,
    ) {}

    public function isActive(): bool
    {
        return $this->status === 'active' && $this->suspendedAt === null;
    }

    public function isVerified(): bool
    {
        return $this->emailVerifiedAt !== null;
    }
}
