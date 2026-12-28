<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require dirname(__DIR__, 2) . '/vendor/autoload.php';

try {
    $bytes = @file_get_contents($argv[1]);
    if ($bytes === false) {
        throw new RuntimeException('Unreadable fixture');
    }
    $package = (new TrackingPlatform\ApnData\GtapParser())->parse($bytes, $argv[2] ?? null, isset($argv[3]) ? (int) $argv[3] : null);
    echo json_encode(['result' => 'none', 'apn_rows' => $package->apnRows, 'carrier_rows' => $package->carrierRows, 'dataset_sha256' => $package->datasetSha256, 'package_sha256' => $package->packageSha256], JSON_THROW_ON_ERROR), PHP_EOL;
} catch (TrackingPlatform\ApnData\ApnDataException $error) {
    echo json_encode(['result' => $error->reason], JSON_THROW_ON_ERROR), PHP_EOL;
}
