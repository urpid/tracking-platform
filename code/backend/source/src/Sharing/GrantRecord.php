<?php

declare(strict_types=1);

namespace TrackingPlatform\Sharing;

if (PHP_SAPI !== 'cli') {
    $scriptFilename = $_SERVER['SCRIPT_FILENAME'] ?? null;
    if (is_string($scriptFilename) && realpath($scriptFilename) === realpath(__FILE__)) {
        http_response_code(404);
        exit;
    }
}

use DateTimeImmutable;

final readonly class GrantRecord
{
    public function __construct(
        public int $id,
        public int $ownerUserId,
        public int $granteeUserId,
        public string $scopeKind,
        public ?int $deviceId,
        public string $permission,
        public DateTimeImmutable $createdAt,
        public ?DateTimeImmutable $revokedAt,
        public ?int $revokedByUserId,
        public ?string $granteeEmail = null,
    ) {}
}
