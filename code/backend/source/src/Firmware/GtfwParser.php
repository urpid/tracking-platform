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

use JsonException;

final class GtfwParser
{
    public function parse(string $bytes): GtfwPackage
    {
        if (strlen($bytes) < 16 || substr($bytes, 0, 4) !== 'GTFW' || ord($bytes[4]) !== 3 || ord($bytes[5]) > 1 || $this->uint16(substr($bytes, 6, 2)) !== 0) {
            throw new FirmwareException('invalid_package_header');
        }
        $manifestLength = $this->uint32(substr($bytes, 8, 4));
        $payloadLength = $this->uint32(substr($bytes, 12, 4));
        if ($manifestLength < 2 || $manifestLength > 4096 || $payloadLength < 1 || strlen($bytes) < 16 + $manifestLength + $payloadLength) {
            throw new FirmwareException('invalid_payload_size');
        }
        $manifestBytes = substr($bytes, 16, $manifestLength);
        if (str_starts_with($manifestBytes, "\xEF\xBB\xBF") || !mb_check_encoding($manifestBytes, 'UTF-8')) {
            throw new FirmwareException('invalid_manifest');
        }
        try {
            $manifest = json_decode($manifestBytes, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new FirmwareException('invalid_manifest');
        }
        if (!is_array($manifest)) {
            throw new FirmwareException('invalid_manifest');
        }
        $manifest = $this->stringKeyed($manifest);
        $format = ord($bytes[4]);
        $this->assertInt($manifest['format_version'] ?? null, $format, 'invalid_manifest');
        $version = $this->string($manifest['firmware_version'] ?? null, 'invalid_manifest');
        if (mb_strlen($version, 'UTF-8') > 64) {
            throw new FirmwareException('firmware_version_length');
        }
        if (preg_match('/\A(?:0|[1-9][0-9]*)\.(?:0|[1-9][0-9]*)\.(?:0|[1-9][0-9]*)(?:-(?:0|[1-9][0-9]*|[0-9A-Za-z-]*[A-Za-z-][0-9A-Za-z-]*)(?:\.(?:0|[1-9][0-9]*|[0-9A-Za-z-]*[A-Za-z-][0-9A-Za-z-]*))*)?(?:\+[0-9A-Za-z-]+(?:\.[0-9A-Za-z-]+)*)?\z/D', $version) !== 1) {
            throw new FirmwareException('invalid_manifest');
        }
        $boardTarget = $this->string($manifest['board_target'] ?? null, 'invalid_manifest');
        $this->assertIdentifier($boardTarget, 'invalid_manifest');
        if (!array_key_exists('board_revision', $manifest)) {
            throw new FirmwareException('invalid_manifest');
        }
        if (($manifest['board_revision'] ?? null) !== null) {
            $this->assertIdentifier($this->string($manifest['board_revision'], 'invalid_manifest'), 'invalid_manifest');
        }
        $manifestSize = $manifest['payload_size'] ?? null;
        $this->assertInt($manifestSize, $payloadLength, 'invalid_payload_size');
        $manifestHash = $this->string($manifest['payload_sha256'] ?? null, 'invalid_manifest');
        if (preg_match('/\A[a-f0-9]{64}\z/D', $manifestHash) !== 1) {
            throw new FirmwareException('invalid_manifest');
        }
        $appEnd = 16 + $manifestLength + $payloadLength;
        $icuSize = $manifest['icu_size'] ?? null;
        $icuHash = $this->string($manifest['icu_sha256'] ?? null, 'invalid_manifest');
        if (!is_int($icuSize) || $icuSize < 1 || $icuSize > 0x460000 || $icuSize % 4 !== 0 ||
            preg_match('/\A[a-f0-9]{64}\z/D', $icuHash) !== 1) {
            throw new FirmwareException('invalid_manifest');
        }
        if ($boardTarget === 'h707' && $payloadLength > intdiv(0x410000 * 85, 100)) {
            throw new FirmwareException('invalid_payload_size');
        }
        $hasFactory = ord($bytes[5]) === 1;
        if ($hasFactory) {
            $bootSize = $manifest['bootloader_size'] ?? null;
            $tableSize = $manifest['partitions_size'] ?? null;
            $factoryHash = $this->string($manifest['factory_sha256'] ?? null, 'invalid_manifest');
            if ($boardTarget !== 'h707' || !is_int($bootSize) || $bootSize < 24 || $bootSize > 0x8000 || $bootSize % 4 !== 0 ||
                !is_int($tableSize) || $tableSize < 256 || $tableSize > 4096 || $tableSize % 4 !== 0 ||
                strlen($bytes) !== $appEnd + $bootSize + $tableSize + 8192 + $icuSize) {
                throw new FirmwareException('invalid_payload_size');
            }
            if (!hash_equals($factoryHash, hash('sha256', substr($bytes, $appEnd))) ||
                substr($bytes, $appEnd + $bootSize + $tableSize, 8192) !== str_repeat("\xff", 8192) ||
                !hash_equals($icuHash, hash('sha256', substr($bytes, -$icuSize)))) {
                throw new FirmwareException('hash_mismatch');
            }
            $this->assertFactoryPartitionTable(substr($bytes, $appEnd + $bootSize, $tableSize));
        } elseif (strlen($bytes) !== $appEnd) {
            throw new FirmwareException('invalid_payload_size');
        }
        $payload = substr($bytes, 16 + $manifestLength, $payloadLength);
        $payloadSha256 = hash('sha256', $payload);
        if (!hash_equals($manifestHash, $payloadSha256)) {
            throw new FirmwareException('hash_mismatch');
        }

        return new GtfwPackage($bytes, $manifest, $payload, hash('sha256', $bytes), $payloadSha256, $hasFactory);
    }

    private function assertFactoryPartitionTable(string $table): void
    {
        $expected = '';
        foreach ([
            ['nvs', 1, 2, 0x9000, 0x5000, 0],
            ['otadata', 1, 0, 0xe000, 0x2000, 0],
            ['app0', 0, 16, 0x10000, 0x410000, 0],
            ['app1', 0, 17, 0x420000, 0x410000, 0],
            ['icu', 1, 64, 0x830000, 0x460000, 2],
            ['config', 1, 130, 0xc90000, 0x360000, 0],
            ['coredump', 1, 3, 0xff0000, 0x10000, 0],
        ] as [$label, $type, $subtype, $offset, $size, $flags]) {
            $expected .= pack('vCCVVa16V', 0x50aa, $type, $subtype, $offset, $size, $label, $flags);
        }
        if (!str_starts_with($table, $expected)) {
            throw new FirmwareException('invalid_factory_partition_table');
        }
        $trailer = substr($table, strlen($expected));
        if (str_starts_with($trailer, "\xeb\xeb")) {
            $checksum = "\xeb\xeb" . str_repeat("\xff", 14) . md5($expected, true);
            if (!str_starts_with($trailer, $checksum)) {
                throw new FirmwareException('invalid_factory_partition_table');
            }
            $trailer = substr($trailer, strlen($checksum));
        }
        if (strspn($trailer, "\xff") !== strlen($trailer)) {
            throw new FirmwareException('invalid_factory_partition_table');
        }
    }

    private function assertInt(mixed $value, int $expected, string $reason): void
    {
        if (!is_int($value) || $value !== $expected) {
            throw new FirmwareException($reason);
        }
    }

    private function uint16(string $bytes): int
    {
        $value = unpack('v', $bytes);
        if (!is_array($value) || !is_int($value[1] ?? null)) {
            throw new FirmwareException('invalid_package_header');
        }
        return $value[1];
    }

    private function uint32(string $bytes): int
    {
        $value = unpack('V', $bytes);
        if (!is_array($value) || !is_int($value[1] ?? null)) {
            throw new FirmwareException('invalid_package_header');
        }
        return $value[1];
    }

    /**
     * @param array<mixed, mixed> $manifest
     * @return array<string, mixed>
     */
    private function stringKeyed(array $manifest): array
    {
        $result = [];
        foreach ($manifest as $key => $value) {
            if (!is_string($key)) {
                throw new FirmwareException('invalid_manifest');
            }
            $result[$key] = $value;
        }
        return $result;
    }

    private function string(mixed $value, string $reason): string
    {
        if (!is_string($value) || $value === '') {
            throw new FirmwareException($reason);
        }
        return $value;
    }

    private function assertIdentifier(string $value, string $reason): void
    {
        if (preg_match('/\A[A-Za-z0-9][A-Za-z0-9._-]{0,63}\z/D', $value) !== 1) {
            throw new FirmwareException($reason);
        }
    }
}
