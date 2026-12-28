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

final readonly class ActionToken
{
    public function __construct(
        public int $id,
        public int $userId,
        public string $kind,
        public ?string $newEmail,
        public \DateTimeImmutable $createdAt,
        public \DateTimeImmutable $expiresAt,
    ) {}
}
