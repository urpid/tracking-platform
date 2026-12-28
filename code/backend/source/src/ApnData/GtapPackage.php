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

final readonly class GtapPackage
{
    public function __construct(
        public string $bytes,
        public string $manifestJson,
        public string $logicSha256,
        public int $providerSchema,
        public int $apnVersion,
        public int $carrierVersion,
        public string $datasetSha256,
        public string $packageSha256,
        public string $payloadSha256,
        public int $payloadSize,
        public int $apnRows,
        public int $carrierRows,
    ) {}
}
