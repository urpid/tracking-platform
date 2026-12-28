<?php

declare(strict_types=1);

namespace TrackingPlatform\Firmware;

if (PHP_SAPI !== 'cli') {
    $scriptFilename = $_SERVER['SCRIPT_FILENAME'] ?? null;
    if (is_string($scriptFilename) && realpath($scriptFilename) === realpath(__FILE__)) {
        http_response_code(404);
        exit;
    }
}

use DateTimeImmutable;

final readonly class FirmwareCatalogRecord
{
    public function __construct(
        public int $id,
        public string $publicId,
        public string $version,
        public string $status,
        public string $boardTarget,
        public string $boardRevision,
        public string $originalFilename,
        public int $packageSizeBytes,
        public ?string $buildReference,
        public ?string $releaseNotes,
        public DateTimeImmutable $createdAt,
        public DateTimeImmutable $updatedAt,
    ) {}
}
