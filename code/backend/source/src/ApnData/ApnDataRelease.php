<?php

declare(strict_types=1);

namespace TrackingPlatform\ApnData;

if (PHP_SAPI !== 'cli') {
    $scriptFilename = $_SERVER['SCRIPT_FILENAME'] ?? null;
    if (is_string($scriptFilename) && realpath($scriptFilename) === realpath(__FILE__)) {
        http_response_code(404);
        exit;
    }
}

final readonly class ApnDataRelease
{
    public function __construct(
        public int $id,
        public string $publicId,
        public string $status,
        public string $logicSha256,
        public int $providerSchema,
        public int $apnVersion,
        public int $carrierVersion,
        public string $datasetSha256,
        public string $packageSha256,
        public int $packageSize,
        public string $filename,
        public string $storageKey,
        public ?string $notes,
    ) {}
}
