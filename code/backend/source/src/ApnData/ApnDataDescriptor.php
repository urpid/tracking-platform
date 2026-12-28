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

final readonly class ApnDataDescriptor
{
    public function __construct(
        public string $logicSha256,
        public int $providerSchema,
        public string $source,
        public ?string $packageSha256,
        public string $datasetSha256,
        public int $apnVersion,
        public int $carrierVersion,
    ) {}

    public static function parse(mixed $value): self
    {
        if ($value instanceof \stdClass) {
            $value = get_object_vars($value);
        }
        if (!is_array($value)) {
            throw new ApnDataException('apn_report');
        }
        $keys = array_keys($value);
        sort($keys, SORT_STRING);
        if ($keys !== ['apn_version', 'carrier_version', 'dataset_sha256', 'logic_sha256', 'package_sha256', 'provider_schema', 'source']) {
            throw new ApnDataException('apn_report');
        }
        foreach (['logic_sha256', 'dataset_sha256'] as $key) {
            if (!is_string($value[$key]) || preg_match('/\A[a-f0-9]{64}\z/D', $value[$key]) !== 1) {
                throw new ApnDataException('apn_report');
            }
        }
        foreach (['provider_schema', 'apn_version', 'carrier_version'] as $key) {
            if (!is_int($value[$key]) || $value[$key] < 0 || $value[$key] > 4294967295) {
                throw new ApnDataException('apn_report');
            }
        }
        if (!in_array($value['source'], ['embedded', 'package'], true)
            || ($value['source'] === 'embedded' && $value['package_sha256'] !== null)
            || ($value['source'] === 'package' && (!is_string($value['package_sha256']) || preg_match('/\A[a-f0-9]{64}\z/D', $value['package_sha256']) !== 1))) {
            throw new ApnDataException('apn_report');
        }
        $packageHash = $value['package_sha256'];
        if ($packageHash !== null && !is_string($packageHash)) {
            throw new ApnDataException('apn_report');
        }
        return new self($value['logic_sha256'], $value['provider_schema'], $value['source'], $packageHash, $value['dataset_sha256'], $value['apn_version'], $value['carrier_version']);
    }
}
