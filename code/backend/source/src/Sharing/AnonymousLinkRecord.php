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

final readonly class AnonymousLinkRecord
{
    public function __construct(
        public int $id,
        public string $publicId,
        public int $deviceId,
        public string $name,
        public string $tokenPrefix,
        public DateTimeImmutable $createdAt,
        public ?DateTimeImmutable $lastUsedAt,
        public ?DateTimeImmutable $revokedAt,
    ) {}
}
